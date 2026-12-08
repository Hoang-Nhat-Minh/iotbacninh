<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrFieldEvent;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrResult;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrDynamicFormParser;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrModelService;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use App\Support\UnicodeNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class OcrWorkspaceController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrFormStatusService $statusService,
        private readonly OcrModelService $modelService,
        private readonly OcrServiceClient $client,
        private readonly OcrDynamicFormParser $dynamicParser
    ) {}

    public function show(LabelOcrForm $form)
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);
        $canApprove = $this->permissions->canApprove($user);
        $canSync = $this->permissions->canSyncTemplates($user);

        if ($this->permissions->isRosterTemplate($form->template_id) && ! $canViewPii) {
            abort(403, 'Bạn không có quyền xem danh sách chứa thông tin cá nhân.');
        }

        $models = LabelOcrModel::query()
            ->where('enabled', true)
            ->orderBy('kind')
            ->orderBy('name')
            ->get(['id', 'name', 'kind', 'provider']);

        $uploadDefaults = $this->modelService->getUploadDefaults($user?->id);
        $defaultModelId = $uploadDefaults['model_id']
            ?? $this->modelService->resolveDefaultModel($form->template_id, null, null, $user?->id)?->id;

        $templates = LabelOcrTemplate::query()
            ->orderBy('template_id')
            ->orderByDesc('id')
            ->get(['id', 'template_id', 'version', 'title', 'pages', 'kind'])
            ->unique('template_id')
            ->values();

        if (! $canViewPii) {
            $templates = $templates
                ->reject(fn (LabelOcrTemplate $t) => $this->permissions->isRosterTemplate($t->template_id, $t->kind))
                ->values();
        }

        $lowConfThreshold = (float) config('services.ocr.low_conf_threshold', 0.8);

        return view('labeling.ocr.workspace', compact(
            'form',
            'canViewPii',
            'canApprove',
            'canSync',
            'models',
            'defaultModelId',
            'templates',
            'lowConfThreshold'
        ));
    }

    public function data(LabelOcrForm $form): JsonResponse
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);
        $canApprove = $this->permissions->canApprove($user);
        $canSync = $this->permissions->canSyncTemplates($user);

        if ($this->permissions->isRosterTemplate($form->template_id) && ! $canViewPii) {
            abort(403, 'Bạn không có quyền truy cập dữ liệu danh sách chứa thông tin cá nhân.');
        }

        $template = $this->statusService->getTemplateForForm($form);
        $pageModels = $form->pages()->orderBy('page_no')->get();
        $pagesByNo = $pageModels->keyBy('page_no');
        $pages = $pageModels->map(fn (LabelOcrPage $p) => [
            'id' => $p->id,
            'page_no' => $p->page_no,
            'status' => $p->status,
            'align_score' => $p->align_score,
            'needs_assignment' => $p->needs_assignment,
            // Markdown toàn trang chứa cả chữ của trường PII → chỉ trả cho người có quyền xem PII
            'meta' => $canViewPii ? $p->meta : collect(is_array($p->meta) ? $p->meta : [])->except(['markdown'])->all(),
            'aligned_url' => ($form->meta['source'] ?? '') === 'markdown' && $template?->exists ? route('labeler.ocr.templates.image', ['template'=>$template, 'page'=>$p->page_no]) : route('labeler.ocr.forms.pages.image', ['form' => $form->id, 'pageNo' => $p->page_no, 'variant' => 'aligned']),
            'original_url' => ($form->meta['source'] ?? '') === 'markdown' && $template?->exists ? route('labeler.ocr.templates.image', ['template'=>$template, 'page'=>$p->page_no]) : route('labeler.ocr.forms.pages.image', ['form' => $form->id, 'pageNo' => $p->page_no, 'variant' => 'original']),
        ])->values();

        $resultsByField = LabelOcrResult::query()
            ->with('job.model:id,name,kind,provider')
            ->whereHas('field', fn ($q) => $q->where('form_id', $form->id))
            ->orderByDesc('id')
            ->get()
            ->groupBy('field_id');

        $fields = $form->fields()
            ->with([
                'ocrModel:id,name,kind,provider',
                'reviewer:id,name',
                'events' => fn ($q) => $q->whereIn('action', ['edit', 'review', 'restore'])->latest('id')->select('id', 'field_id', 'user_id', 'action'),
            ])
            ->orderBy('page_no')
            ->orderBy('id')
            ->get()
            ->map(function (LabelOcrField $field) use ($form, $template, $canViewPii, $canApprove, $resultsByField, $pagesByNo): array {
                $def = $this->statusService->resolveFieldView($template, $field->field_key);
                $isPii = $this->statusService->isFieldPii($template, $field->field_key, $form->template_id);
                $masked = $isPii && ! $canViewPii;

                $pg = $pagesByNo->get($field->page_no);
                $pgMeta = is_array($pg?->meta) ? $pg->meta : [];
                $rawNorm = $pgMeta['field_bboxes'][$field->field_key] ?? null;
                $scanBboxNorm = null;
                if (is_array($rawNorm) && count($rawNorm) === 4) {
                    $vals = array_map('floatval', array_values($rawNorm));
                    if ($vals[2] > 0 && $vals[3] > 0) {
                        $scanBboxNorm = $vals;
                    }
                }
                $isRealScanPage = ! empty($pgMeta['is_real_scan'])
                    || ($pgMeta['bbox_source'] ?? null) === 'scan'
                    || ! empty($pgMeta['original_png_path'])
                    || (is_string($pg?->original_path) && strtolower(pathinfo($pg->original_path, PATHINFO_EXTENSION)) === 'pdf');

                $fieldResults = $masked ? collect() : ($resultsByField->get($field->id) ?? collect());
                $hasHumanEdit = $field->status === 'approved' || $field->events->isNotEmpty();
                $latestRes = $hasHumanEdit ? $fieldResults->first() : null;
                $suggestion = null;
                if ($latestRes !== null && (string) ($latestRes->text ?? '') !== (string) ($field->value ?? '')) {
                    $suggestion = [
                        'id' => $latestRes->id,
                        'text' => $latestRes->text,
                        'conf' => $latestRes->conf,
                        'latency_ms' => $latestRes->latency_ms,
                        'model_id' => $latestRes->job?->model_id,
                        'model_name' => $latestRes->job?->model?->name ?? 'OCR mới',
                        'created_at' => $latestRes->created_at?->format('H:i d/m'),
                    ];
                }

                $modelResults = [];
                if (! $masked && $fieldResults->isNotEmpty()) {
                    $seenModels = [];
                    foreach ($fieldResults as $resItem) {
                        $mKey = (string) ($resItem->job?->model_id ?? ('job:' . $resItem->job_id));
                        if (isset($seenModels[$mKey])) {
                            continue;
                        }
                        $seenModels[$mKey] = true;
                        $modelResults[] = [
                            'id' => $resItem->id,
                            'text' => $resItem->text,
                            'conf' => $resItem->conf,
                            'latency_ms' => $resItem->latency_ms,
                            'model_id' => $resItem->job?->model_id,
                            'model_name' => $resItem->job?->model?->name ?? 'OCR',
                            'model_kind' => $resItem->job?->model?->kind ?? 'local',
                            'provider' => $resItem->job?->model?->provider ?? '',
                            'created_at' => $resItem->created_at?->format('H:i d/m'),
                        ];
                        if (count($modelResults) >= 6) {
                            break;
                        }
                    }
                }

                return [
                    'id' => $field->id,
                    'field_key' => $field->field_key,
                    'page_no' => $field->page_no,
                    'type' => $def['type'] ?? 'text_line',
                    'question' => $def['question'] ?? null,
                    'prompt' => $def['prompt'] ?? null,
                    'label' => $def['label'] ?? $field->field_key,
                    'table_id' => $def['table_id'] ?? null,
                    'verbatim' => (bool) ($def['verbatim'] ?? false),
                    'bbox_norm' => $scanBboxNorm,
                    'bbox' => $scanBboxNorm !== null ? null : ($isRealScanPage ? null : ($def['bbox'] ?? null)),
                    'bbox_source' => $scanBboxNorm !== null ? 'scan' : ($isRealScanPage ? 'none' : 'template'),
                    'options' => $def['options'] ?? null,
                    'columns' => $def['columns'] ?? null,
                    'rows' => $def['rows'] ?? null,
                    'pii' => $isPii,
                    'pii_masked' => $masked,
                    'review_blocked' => ! $canApprove
                        || (config('services.ocr.cross_review') && (int) $field->events->whereIn('action', ['edit', 'restore'])->first()?->user_id === Auth::id()),
                    'value' => $masked ? '[Đã ẩn dữ liệu cá nhân]' : $field->value,
                    'value_delta' => $masked ? null : $this->sanitizeStoredDelta($field->value_delta, $field->value ?? $field->ocr_text),
                    'ocr_text' => $masked ? null : $field->ocr_text,
                    'ocr_conf' => $field->ocr_conf,
                    'words' => $masked ? [] : ($field->words ?? []),
                    'ink_ratios' => $field->ink_ratios,
                    'status' => $field->status,
                    'ocr_model' => $field->ocrModel?->only(['id', 'name', 'kind', 'provider']),
                    'reviewer' => $field->reviewer?->only(['id', 'name']),
                    'reviewed_at' => $field->reviewed_at?->toIso8601String(),
                    'latest_suggestion' => $suggestion,
                    'model_results' => $modelResults,
                ];
            })
            ->values();

        $maskedFieldIds = $fields->where('pii_masked', true)->pluck('id')->all();

        $marks = $form->marks()
            ->with(['creator:id,name', 'comments.user:id,name'])
            ->latest()
            ->get()
            ->reject(fn ($m) => ! $canViewPii && in_array($m->field_id, $maskedFieldIds, true))
            ->map(fn ($m) => [
                'id' => $m->id,
                'field_id' => $m->field_id,
                'char_range' => $m->char_range,
                'bbox' => $m->bbox,
                'color' => $m->color,
                'created_by' => $m->creator?->only(['id', 'name']),
                'resolved_at' => $m->resolved_at?->toIso8601String(),
                'comments' => $m->comments->map(fn ($c) => [
                    'id' => $c->id,
                    'body' => $c->body,
                    'user' => $c->user?->only(['id', 'name']),
                    'created_at' => $c->created_at?->format('H:i d/m'),
                ])->values(),
            ])
            ->values();

        $linkedForms = [];
        if ($template?->kind === 'roster' && is_array($template->schema['rows'] ?? null)) {
            $codes = collect($template->schema['rows'])->pluck('ma_phieu')->filter()->values()->all();
            if (! empty($codes)) {
                $targetTpl = $template->schema['links_to'] ?? null;
                $matches = LabelOcrForm::query()
                    ->when($targetTpl, fn ($q) => $q->where('template_id', $targetTpl))
                    ->whereIn('code', $codes)
                    ->with(['fields' => fn ($q) => $q->whereIn('field_key', ['c01.ho_ten', 'ho_ten'])])
                    ->get()
                    ->keyBy('code');

                foreach ($codes as $code) {
                    $linked = $matches->get($code);
                    $linkedForms[$code] = $linked ? [
                        'id' => $linked->id,
                        'code' => $linked->code,
                        'status' => $linked->status,
                        'name' => $linked->fields->first()?->value,
                        'url' => route('labeler.ocr.forms.show', $linked->id),
                    ] : null;
                }
            }
        }

        return response()->json([
            'success' => true,
            'form' => [
                'id' => $form->id,
                'code' => $form->code,
                'template_id' => $form->template_id,
                'template_version' => $form->template_version,
                'status' => $form->status,
                'location' => $form->location,
                'surveyor' => $form->surveyor,
                'meta' => $form->meta,
            ],
            'template' => $template ? [
                'id' => $template->exists ? $template->id : null,
                'template_id' => $template->template_id,
                'version' => $template->version,
                'kind' => $template->kind,
                'title' => $template->title,
                'pages' => $template->pages,
                'is_auto_generated' => ! $template->exists && ! empty($template->schema['auto_generated']),
                'schema' => $template->schema,
            ] : null,
            'pages' => $pages,
            'fields' => $fields,
            'marks' => $marks,
            'linked_forms' => $linkedForms,
            'available_models' => LabelOcrModel::query()
                ->where('enabled', true)
                ->orderBy('kind')
                ->orderBy('name')
                ->get(['id', 'name', 'kind', 'provider'])
                ->values(),
            'permissions' => [
                'can_view_pii' => $canViewPii,
                'can_approve' => $canApprove,
            ],
            'low_conf_threshold' => (float) config('services.ocr.low_conf_threshold', 0.8),
        ]);
    }

    public function saveField(Request $request, LabelOcrForm $form, LabelOcrField $field): JsonResponse
    {
        if ($field->form_id !== $form->id) {
            abort(404);
        }

        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);
        $canApprove = $this->permissions->canApprove($user);
        $canSync = $this->permissions->canSyncTemplates($user);
        $template = $this->statusService->getTemplateForForm($form);

        if (! $canViewPii && ($this->permissions->isRosterTemplate($form->template_id) || $this->statusService->isFieldPii($template, $field->field_key, $form->template_id))) {
            abort(403, 'Bạn không có quyền chỉnh sửa trường dữ liệu cá nhân.');
        }

        $rawInput = $request->all();
        if ($request->isJson() && $request->getContent() !== '') {
            $decoded = json_decode($request->getContent(), true);
            if (is_array($decoded)) {
                $rawInput = $decoded;
            }
        }

        $validated = Validator::make($rawInput, [
            'value' => 'nullable|string|max:65000',
            'value_delta' => 'nullable|array|max:5000',
            'value_delta.ops' => 'required_with:value_delta|array|max:5000',
            'value_delta.ops.*.insert' => 'present|string',
            'value_delta.ops.*.attributes' => 'sometimes|array',
            'status' => 'nullable|string|in:pending,edited,approved,needs_review',
            'ink_ratios' => 'nullable|array|max:200',
        ])->validate();

        $hasDeltaInput = array_key_exists('value_delta', $rawInput);
        $normalizedDelta = $hasDeltaInput ? $this->normalizeDelta($rawInput['value_delta']) : null;

        if (($validated['status'] ?? null) === 'approved' && ! $canApprove) {
            abort(403, 'Chỉ người có thẩm quyền (Quản trị viên) mới được duyệt trường OCR.');
        }

        return DB::transaction(function () use ($validated, $hasDeltaInput, $normalizedDelta, $field, $form, $user, $canApprove) {
            $form = LabelOcrForm::lockForUpdate()->findOrFail($form->id);
            $field = $form->fields()->lockForUpdate()->findOrFail($field->id);
            $oldValue = $field->value;
            $oldStatus = $field->status;
            $newValue = array_key_exists('value', $validated)
                ? UnicodeNormalizer::nfc($validated['value'])
                : $field->value;

            $newStatus = $validated['status'] ?? ($newValue !== $oldValue ? 'edited' : $oldStatus);
            if ($newStatus === 'approved' && ($oldStatus !== 'approved' || ($validated['status'] ?? null) === 'approved')) {
                if (! $canApprove) {
                    abort(403, 'Chỉ người có thẩm quyền (Quản trị viên) mới được duyệt trường OCR.');
                }
                $this->statusService->assertReviewer($field, $user->id, $newValue !== $oldValue);
            }

            $changed = $newValue !== $oldValue
                || $newStatus !== $oldStatus
                || ($hasDeltaInput && $normalizedDelta !== $field->value_delta)
                || (array_key_exists('ink_ratios', $validated) && $validated['ink_ratios'] !== $field->ink_ratios);

            if ($changed) {
                $action = ($newStatus === 'approved' && $oldStatus !== 'approved') ? 'review' : 'edit';

                if ($oldValue !== $newValue) {
                    $field->value_delta = null;
                }
                $field->value = $newValue;
                if ($hasDeltaInput) {
                    $field->value_delta = $normalizedDelta;
                }
                if (array_key_exists('ink_ratios', $validated)) {
                    $field->ink_ratios = $validated['ink_ratios'];
                }
                $field->status = $newStatus;

                if ($newStatus === 'approved') {
                    $field->reviewed_by = $user?->id;
                    $field->reviewed_at = now();
                } elseif ($oldStatus === 'approved' && $newStatus !== 'approved') {
                    $field->reviewed_by = null;
                    $field->reviewed_at = null;
                }

                $field->save();

                LabelOcrFieldEvent::create([
                    'field_id' => $field->id,
                    'user_id' => $user?->id,
                    'action' => $action,
                    'old_value' => $oldValue,
                    'new_value' => $newValue,
                    'meta' => [
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus,
                    ],
                ]);
            }

            $formStatus = $this->statusService->refreshFormStatus($form);
            $reviewer = $field->reviewed_by !== null
                ? $field->reviewer()->first(['id', 'name'])?->only(['id', 'name'])
                : null;

            return response()->json([
                'success' => true,
                'form_status' => $formStatus,
                'field' => [
                    'id' => $field->id,
                    'value' => $field->value,
                    'value_delta' => $this->sanitizeStoredDelta($field->value_delta, $field->value ?? $field->ocr_text),
                    'ink_ratios' => $field->ink_ratios,
                    'status' => $field->status,
                    'reviewer' => $reviewer,
                    'reviewed_at' => $field->reviewed_at?->toIso8601String(),
                ],
            ]);
        });
    }

    public function approvePage(Request $request, LabelOcrForm $form, int $pageNo): JsonResponse
    {
        $user = Auth::user();
        if (! $this->permissions->canApprove($user)) {
            abort(403, 'Chỉ người có thẩm quyền (Quản trị viên) mới được duyệt trang OCR.');
        }

        $canViewPii = $this->permissions->canViewPii($user);

        if ($this->permissions->isRosterTemplate($form->template_id) && ! $canViewPii) {
            abort(403, 'Bạn không có quyền duyệt danh sách chứa thông tin cá nhân.');
        }

        $template = $this->statusService->getTemplateForForm($form);
        $approvedCount = 0;
        $formStatus = DB::transaction(function () use ($template, $form, $pageNo, $canViewPii, $user, &$approvedCount) {
            $form = LabelOcrForm::lockForUpdate()->findOrFail($form->id);
            $fields = $form->fields()->where('page_no', $pageNo)->lockForUpdate()->get();
            foreach ($fields as $field) {
                if (! $canViewPii && $this->statusService->isFieldPii($template, $field->field_key, $form->template_id)) {
                    continue;
                }
                if ($field->status === 'approved') {
                    continue;
                }

                $this->statusService->assertReviewer($field, $user->id);
                $oldStatus = $field->status;
                $field->status = 'approved';
                $field->reviewed_by = $user?->id;
                $field->reviewed_at = now();
                $field->save();

                LabelOcrFieldEvent::create([
                    'field_id' => $field->id,
                    'user_id' => $user?->id,
                    'action' => 'review',
                    'old_value' => $field->value,
                    'new_value' => $field->value,
                    'meta' => [
                        'old_status' => $oldStatus,
                        'new_status' => 'approved',
                    ],
                ]);
                $approvedCount++;
            }
            return $this->statusService->refreshFormStatus($form);
        });

        return response()->json([
            'success' => true,
            'approved_count' => $approvedCount,
            'form_status' => $formStatus,
        ]);
    }

    public function assignPage(Request $request, LabelOcrForm $form, int $pageNo): JsonResponse
    {
        $user = Auth::user();
        if ($this->permissions->isRosterTemplate($form->template_id) && ! $this->permissions->canViewPii($user)) {
            abort(403, 'Bạn không có quyền thao tác trên danh sách chứa thông tin cá nhân.');
        }

        $validated = $request->validate([
            'template_id' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/i'],
            'target_page_no' => 'required|integer|min:1|max:50',
            'page_id' => 'nullable|integer',
        ]);

        if (! empty($validated['template_id']) && $this->permissions->isRosterTemplate($validated['template_id']) && ! $this->permissions->canViewPii($user)) {
            abort(403, 'Bạn không có quyền gán sang mẫu chứa thông tin cá nhân.');
        }

        $pageQuery = LabelOcrPage::query()->where('form_id', $form->id);
        if (! empty($validated['page_id'])) {
            $pageQuery->where('id', (int) $validated['page_id']);
        } else {
            $pageQuery->where('page_no', $pageNo);
        }
        $page = $pageQuery->firstOrFail();

        $page->page_no = (int) $validated['target_page_no'];
        $page->needs_assignment = false;
        if ($page->status === 'pending') {
            $page->status = 'ready';
        }
        $page->save();

        if (! empty($validated['template_id'])) {
            $tpl = LabelOcrTemplate::query()
                ->where('template_id', $validated['template_id'])
                ->orderByDesc('id')
                ->first();
            $form->template_id = (string) $validated['template_id'];
            if ($tpl !== null) {
                $form->template_version = $tpl->version;
            }
            $form->save();
        }

        $formStatus = $this->statusService->refreshFormStatus($form);

        return response()->json([
            'success' => true,
            'form_status' => $formStatus,
            'page' => $page->only(['id', 'page_no', 'needs_assignment', 'status']),
        ]);
    }

    public function reorderPages(Request $request, LabelOcrForm $form): JsonResponse
    {
        if ($this->permissions->isRosterTemplate($form->template_id) && ! $this->permissions->canViewPii(Auth::user())) {
            abort(403);
        }

        $validated = $request->validate([
            'page_ids' => 'required|array|min:1',
            'page_ids.*' => 'integer',
        ]);

        DB::transaction(function () use ($form, $validated): void {
            foreach (array_values($validated['page_ids']) as $idx => $pageId) {
                LabelOcrPage::query()
                    ->where('form_id', $form->id)
                    ->where('id', (int) $pageId)
                    ->update(['page_no' => $idx + 1]);
            }
        });

        return response()->json(['success' => true]);
    }

    public function reocr(Request $request, LabelOcrForm $form): JsonResponse
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);

        if ($this->permissions->isRosterTemplate($form->template_id) && ! $canViewPii) {
            abort(403, 'Bạn không có quyền thao tác trên danh sách chứa thông tin cá nhân.');
        }

        $validated = $request->validate([
            'model_id' => 'required|integer|exists:label_ocr_models,id',
            'scope' => 'required|in:form,page,field',
            'page_no' => 'nullable|integer|min:1',
            'field_ids' => 'nullable|array',
            'field_ids.*' => 'integer',
            'variant' => 'nullable|in:original,aligned',
            'region' => 'nullable|array|size:4',
            'region.*' => 'numeric|min:0',
            'image_width' => 'nullable|integer|min:1|max:20000',
            'image_height' => 'nullable|integer|min:1|max:20000',
        ]);

        $regionPayload = null;
        if (isset($validated['region'])) {
            if ($validated['scope'] !== 'field' || count($validated['field_ids'] ?? []) !== 1) {
                return response()->json([
                    'success' => false,
                    'message' => 'OCR theo vùng khoanh chỉ áp dụng cho 1 trường.',
                ], 422);
            }

            $rx = (float) $validated['region'][0];
            $ry = (float) $validated['region'][1];
            $rw = (float) $validated['region'][2];
            $rh = (float) $validated['region'][3];

            if ($rw < 4 || $rh < 4) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vùng khoanh quá nhỏ để OCR (tối thiểu 4×4 pixel).',
                ], 422);
            }

            $regionPayload = [
                'box' => [round($rx, 2), round($ry, 2), round($rw, 2), round($rh, 2)],
                'variant' => $validated['variant'] ?? 'original',
                'page_no' => isset($validated['page_no']) ? (int) $validated['page_no'] : null,
                'image_size' => (isset($validated['image_width'], $validated['image_height']))
                    ? [(int) $validated['image_width'], (int) $validated['image_height']]
                    : null,
            ];
        }

        $model = LabelOcrModel::findOrFail((int) $validated['model_id']);
        if (! $model->enabled) {
            return response()->json([
                'success' => false,
                'message' => "Mô hình \"{$model->name}\" đang tắt.",
            ], 422);
        }

        if (in_array($model->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($model)) {
            return response()->json([
                'success' => false,
                'message' => "Chưa nhập API key cho mô hình \"{$model->name}\".",
            ], 422);
        }

        if (! $this->modelService->consumeRateLimit($model)) {
            return response()->json([
                'success' => false,
                'message' => "Đã chạm giới hạn lượt gọi/phút của mô hình \"{$model->name}\".",
            ], 429);
        }

        $template = $this->statusService->getTemplateForForm($form);

        $fieldsQuery = $form->fields()->with([
            'events' => fn ($q) => $q->whereIn('action', ['edit', 'review', 'restore'])->latest('id')->select('id', 'field_id', 'user_id', 'action'),
        ]);
        if ($validated['scope'] === 'page') {
            $fieldsQuery->where('page_no', (int) ($validated['page_no'] ?? 1));
        } elseif ($validated['scope'] === 'field') {
            $fieldsQuery->whereIn('id', $validated['field_ids'] ?? []);
        }

        $targetFields = $fieldsQuery->orderBy('page_no')->orderBy('id')->get()
            ->reject(function (LabelOcrField $f) use ($template, $form, $canViewPii): bool {
                $def = $this->statusService->resolveFieldView($template, $f->field_key);
                if (($def['type'] ?? null) === 'signature') {
                    return true;
                }
                if (! $canViewPii && $this->statusService->isFieldPii($template, $f->field_key, $form->template_id)) {
                    return true;
                }

                return false;
            })
            ->values();

        if ($targetFields->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Không có trường hợp lệ để OCR lại trong phạm vi đã chọn.',
            ], 422);
        }

        $pagesByNo = $form->pages()->get()->keyBy('page_no');
        $updatedCount = 0;
        $piiRedirectedCount = 0;
        $suggestions = [];
        $emptyRegionResult = false;

        try {
            if ($model->kind === 'online') {
                [$piiFields, $nonPiiFields] = $targetFields->partition(
                    fn (LabelOcrField $f) => $this->modelService->isFieldBlockedFromOnline($template, $f->field_key, $form->template_id)
                );

                if ($nonPiiFields->isNotEmpty()) {
                    $this->dispatchReocrGroup(
                        $model,
                        $nonPiiFields->values(),
                        (string) $validated['scope'],
                        $form,
                        $template,
                        $pagesByNo,
                        $user?->id,
                        $updatedCount,
                        $suggestions,
                        $regionPayload,
                        $emptyRegionResult
                    );
                }

                if ($piiFields->isNotEmpty()) {
                    $piiRedirectedCount = $piiFields->count();
                    $localFallback = $this->modelService->resolveFallbackLocalModel($model);
                    if ($localFallback !== null) {
                        $this->dispatchReocrGroup(
                            $localFallback,
                            $piiFields->values(),
                            (string) $validated['scope'],
                            $form,
                            $template,
                            $pagesByNo,
                            $user?->id,
                            $updatedCount,
                            $suggestions,
                            $regionPayload,
                            $emptyRegionResult
                        );
                    }
                }
            } else {
                $this->dispatchReocrGroup(
                    $model,
                    $targetFields,
                    (string) $validated['scope'],
                    $form,
                    $template,
                    $pagesByNo,
                    $user?->id,
                    $updatedCount,
                    $suggestions,
                    $regionPayload,
                    $emptyRegionResult
                );
            }
        } catch (OcrServiceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 502);
        }

        $formStatus = $this->statusService->refreshFormStatus($form);

        return response()->json([
            'success' => true,
            'updated_count' => $updatedCount,
            'suggestion_count' => count($suggestions),
            'pii_redirected_count' => $piiRedirectedCount,
            'empty_region_result' => $emptyRegionResult,
            'suggestions' => $suggestions,
            'form_status' => $formStatus,
        ]);
    }

    public function applyResult(LabelOcrForm $form, LabelOcrField $field, LabelOcrResult $result): JsonResponse
    {
        if ($field->form_id !== $form->id || $result->field_id !== $field->id) {
            abort(404);
        }

        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);
        $template = $this->statusService->getTemplateForForm($form);

        if (! $canViewPii && ($this->permissions->isRosterTemplate($form->template_id) || $this->statusService->isFieldPii($template, $field->field_key, $form->template_id))) {
            abort(403, 'Bạn không có quyền cập nhật trường dữ liệu cá nhân.');
        }

        $result->loadMissing('job');
        $oldValue = $field->value;
        $newValue = UnicodeNormalizer::nfc((string) ($result->text ?? ''));

        $field->value = $newValue;
        $field->value_delta = null;
        $field->ocr_conf = $result->conf;
        $field->words = $result->words;
        if ($result->job?->model_id) {
            $field->ocr_model_id = $result->job->model_id;
        }
        $field->status = 'edited';
        $field->reviewed_by = null;
        $field->reviewed_at = null;
        $field->save();

        LabelOcrFieldEvent::create([
            'field_id' => $field->id,
            'user_id' => $user?->id,
            'action' => 'edit',
            'old_value' => $oldValue,
            'new_value' => $newValue,
            'meta' => [
                'applied_result_id' => $result->id,
                'model_id' => $result->job?->model_id,
            ],
        ]);

        $formStatus = $this->statusService->refreshFormStatus($form);

        return response()->json([
            'success' => true,
            'form_status' => $formStatus,
            'field' => [
                'id' => $field->id,
                'value' => $field->value,
                'status' => $field->status,
            ],
        ]);
    }

    /**
     * Tách nhanh phiếu OCR tự do dạng markdown cũ (`pXX.noi_dung`) thành biểu mẫu có cấu trúc
     * ngay trên dữ liệu OCR đã lưu mà không cần gọi lại API OCR.
     */
    public function extractFields(Request $request, LabelOcrForm $form): JsonResponse
    {
        $user = Auth::user();
        if (! $this->permissions->canAccessForm($user, $form)) {
            abort(403, 'Bạn không có quyền thao tác trên phiếu này.');
        }

        if ($form->template_id !== 'freeform') {
            return response()->json([
                'success' => false,
                'message' => 'Tính năng tách trường tự động chỉ áp dụng cho phiếu OCR tự do.',
            ], 422);
        }

        $pages = $form->pages()->orderBy('page_no')->get();
        if ($pages->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Phiếu chưa có trang dữ liệu OCR để tách biểu mẫu.',
            ], 422);
        }

        $result = DB::transaction(function () use ($form, $pages, $user): array {
            $form = LabelOcrForm::lockForUpdate()->findOrFail($form->id);
            $formMeta = is_array($form->meta) ? $form->meta : [];
            $existingAuto = is_array($formMeta['auto_schema'] ?? null) ? $formMeta['auto_schema'] : [];
            $schemaFields = [];
            $totalExtracted = 0;
            $detectedTitle = is_string($existingAuto['title'] ?? null) && trim($existingAuto['title']) !== ''
                ? trim($existingAuto['title'])
                : null;

            foreach ($pages as $page) {
                $pno = max(1, (int) $page->page_no);
                $pgMeta = is_array($page->meta) ? $page->meta : [];
                $legacyKey = sprintf('p%02d.noi_dung', $pno);
                $legacyField = $form->fields()->where('field_key', $legacyKey)->first();

                $rawText = is_string($pgMeta['markdown'] ?? null) && trim($pgMeta['markdown']) !== ''
                    ? (string) $pgMeta['markdown']
                    : (string) ($legacyField?->ocr_text ?? $legacyField?->value ?? '');
                if (trim($rawText) === '') {
                    continue;
                }

                $rawWords = is_array($legacyField?->words) ? $legacyField->words : [];
                $fallbackBox = is_array($pgMeta['field_bboxes'][$legacyKey] ?? null)
                    ? $pgMeta['field_bboxes'][$legacyKey]
                    : null;

                $parsed = $this->dynamicParser->extractStructuredPage($rawText, $pno, $rawWords, $fallbackBox);
                if (! $parsed['is_structured'] || empty($parsed['field_values'])) {
                    continue;
                }

                if ($detectedTitle === null && ! empty($parsed['title'])) {
                    $detectedTitle = (string) $parsed['title'];
                }

                if (empty($form->code) && ! empty($parsed['metadata']['code'])) {
                    $form->code = UnicodeNormalizer::nfc((string) $parsed['metadata']['code']);
                }
                if (empty($form->location) && ! empty($parsed['metadata']['location'])) {
                    $form->location = UnicodeNormalizer::nfc((string) $parsed['metadata']['location']);
                }
                if (empty($form->surveyor) && ! empty($parsed['metadata']['surveyor'])) {
                    $form->surveyor = UnicodeNormalizer::nfc((string) $parsed['metadata']['surveyor']);
                }

                $schemaFields = array_merge($schemaFields, $parsed['schema_fields']);
                $newKeys = [];

                foreach ($parsed['field_values'] as $fd) {
                    $fk = (string) $fd['field_key'];
                    $newKeys[] = $fk;
                    $ocrText = UnicodeNormalizer::nfc((string) ($fd['ocr_text'] ?? ''));

                    $existing = $form->fields()->where('field_key', $fk)->first();
                    if ($existing !== null) {
                        $hasEdit = $existing->status === 'approved'
                            || $existing->events()->whereIn('action', ['edit', 'review', 'restore'])->exists();
                        if (! $hasEdit) {
                            $existing->update([
                                'page_no' => $pno,
                                'value' => $ocrText,
                                'value_delta' => null,
                                'ocr_text' => $ocrText,
                                'words' => is_array($fd['words'] ?? null) ? $fd['words'] : null,
                                'ink_ratios' => is_array($fd['ink_ratios'] ?? null) ? $fd['ink_ratios'] : null,
                                'ocr_model_id' => $legacyField?->ocr_model_id ?? $existing->ocr_model_id,
                                'status' => 'pending',
                            ]);
                        }
                    } else {
                        $created = LabelOcrField::create([
                            'form_id' => $form->id,
                            'field_key' => $fk,
                            'page_no' => $pno,
                            'value' => $ocrText,
                            'ocr_text' => $ocrText,
                            'ocr_conf' => null,
                            'words' => is_array($fd['words'] ?? null) ? $fd['words'] : null,
                            'ink_ratios' => is_array($fd['ink_ratios'] ?? null) ? $fd['ink_ratios'] : null,
                            'ocr_model_id' => $legacyField?->ocr_model_id,
                            'status' => 'pending',
                        ]);
                        LabelOcrFieldEvent::create([
                            'field_id' => $created->id,
                            'user_id' => $user?->id,
                            'action' => 'ocr',
                            'old_value' => null,
                            'new_value' => $ocrText,
                            'meta' => ['extracted_from_freeform' => true],
                        ]);
                    }
                    $totalExtracted++;
                }

                // Cập nhật bbox chuẩn hóa cho các trường mới trên trang
                $existingBoxes = is_array($pgMeta['field_bboxes'] ?? null) ? $pgMeta['field_bboxes'] : [];
                unset($existingBoxes[$legacyKey]);
                $pgMeta['field_bboxes'] = array_merge($existingBoxes, $parsed['field_bboxes']);
                $pgMeta['bbox_source'] = 'scan';
                $page->meta = $pgMeta;
                $page->save();

                // Xóa trường legacy `pXX.noi_dung` nếu chưa được duyệt và không còn nằm trong danh sách trường mới
                if ($legacyField !== null && ! in_array($legacyKey, $newKeys, true) && $legacyField->status !== 'approved') {
                    $hasMarks = $form->marks()->where('field_id', $legacyField->id)->exists();
                    if (! $hasMarks) {
                        $legacyField->delete();
                    }
                }
            }

            if ($totalExtracted === 0 || empty($schemaFields)) {
                return ['extracted' => 0, 'form_status' => $form->status];
            }

            $fallbackTitle = is_string($formMeta['source_filename'] ?? null) && trim($formMeta['source_filename']) !== ''
                ? pathinfo($formMeta['source_filename'], PATHINFO_FILENAME)
                : 'Phiếu OCR tự do';

            $formMeta['auto_schema'] = [
                'template_id' => 'freeform',
                'version' => '1.0',
                'kind' => 'questionnaire',
                'title' => $detectedTitle ?: $fallbackTitle,
                'pages' => max(1, (int) $pages->max('page_no')),
                'auto_generated' => true,
                'fields' => $schemaFields,
            ];
            $form->meta = $formMeta;
            $form->save();

            $newStatus = $this->statusService->refreshFormStatus($form);

            return ['extracted' => $totalExtracted, 'form_status' => $newStatus];
        });

        if ($result['extracted'] === 0) {
            return response()->json([
                'success' => false,
                'message' => 'Nội dung hiện tại là đoạn văn đơn giản, không tìm thấy thêm cấu trúc trường/bảng để tách.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'fields_count' => $result['extracted'],
            'form_status' => $result['form_status'],
            'message' => "Đã tự động tách {$result['extracted']} trường biểu mẫu từ nội dung OCR.",
        ]);
    }

    /**
     * Lưu cấu trúc biểu mẫu tự sinh của phiếu OCR tự do thành một Mẫu phiếu tái sử dụng trong DB (chỉ Admin).
     */
    public function saveAsTemplate(Request $request, LabelOcrForm $form): JsonResponse
    {
        $user = Auth::user();
        if (! $this->permissions->canSyncTemplates($user)) {
            abort(403, 'Chỉ Quản trị viên mới có quyền lưu mẫu phiếu mới.');
        }

        $validated = $request->validate([
            'template_id' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/i', 'not_in:auto,freeform'],
            'title' => 'required|string|max:255',
            'audience' => 'nullable|string|max:255',
        ], [
            'template_id.required' => 'Vui lòng nhập mã mẫu phiếu.',
            'template_id.regex' => 'Mã mẫu chỉ gồm chữ thường, số, gạch dưới hoặc gạch ngang.',
            'template_id.not_in' => 'Mã mẫu không được trùng với từ khóa hệ thống (auto, freeform).',
            'title.required' => 'Vui lòng nhập tên mẫu phiếu.',
        ]);

        $templateId = strtolower(trim((string) $validated['template_id']));
        if (LabelOcrTemplate::query()->where('template_id', $templateId)->exists()) {
            return response()->json([
                'success' => false,
                'message' => "Mã loại phiếu '{$templateId}' đã tồn tại.",
            ], 422);
        }

        $formMeta = is_array($form->meta) ? $form->meta : [];
        $autoSchema = is_array($formMeta['auto_schema'] ?? null) ? $formMeta['auto_schema'] : [];
        $schemaFields = is_array($autoSchema['fields'] ?? null) ? $autoSchema['fields'] : [];

        if (empty($schemaFields)) {
            $schemaFields = $form->fields()
                ->orderBy('page_no')
                ->orderBy('id')
                ->get()
                ->map(fn (LabelOcrField $f) => [
                    'id' => (string) $f->field_key,
                    'page' => max(1, (int) $f->page_no),
                    'question' => "Trang {$f->page_no}",
                    'label' => (string) $f->field_key,
                    'type' => 'text_block',
                    'verbatim' => true,
                    'pii' => false,
                ])
                ->values()
                ->all();
        }

        if (empty($schemaFields)) {
            return response()->json([
                'success' => false,
                'message' => 'Phiếu chưa có trường dữ liệu nào để lưu thành mẫu.',
            ], 422);
        }

        $title = UnicodeNormalizer::nfc(trim((string) $validated['title'])) ?? trim((string) $validated['title']);
        $audience = filled($validated['audience'] ?? null)
            ? UnicodeNormalizer::nfc(trim((string) $validated['audience']))
            : null;
        $pagesCount = max(1, (int) $form->pages()->max('page_no'), (int) ($autoSchema['pages'] ?? 1));

        $template = DB::transaction(function () use ($form, $templateId, $title, $audience, $pagesCount, $schemaFields): LabelOcrTemplate {
            $tpl = LabelOcrTemplate::create([
                'template_id' => $templateId,
                'version' => '1.0',
                'kind' => 'questionnaire',
                'title' => $title,
                'audience' => $audience,
                'pages' => $pagesCount,
                'schema' => [
                    'template_id' => $templateId,
                    'version' => '1.0',
                    'kind' => 'questionnaire',
                    'title' => $title,
                    'audience' => $audience,
                    'pages' => $pagesCount,
                    'custom' => true,
                    'fields' => $schemaFields,
                ],
                'synced_at' => null,
            ]);

            $form->template_id = $templateId;
            $form->template_version = '1.0';
            $form->save();

            return $tpl;
        });

        return response()->json([
            'success' => true,
            'message' => "Đã lưu mẫu phiếu mới {$template->template_id} ({$template->title}).",
            'template' => $template,
        ], 201);
    }

    /**
     * @param  Collection<int, LabelOcrField>  $fieldsGroup
     * @param  Collection<int, LabelOcrPage>  $pagesByNo
     * @param  array<int, array<string, mixed>>  $suggestions
     */
    private function dispatchReocrGroup(
        LabelOcrModel $model,
        Collection $fieldsGroup,
        string $scope,
        LabelOcrForm $form,
        ?LabelOcrTemplate $template,
        Collection $pagesByNo,
        ?int $userId,
        int &$updatedCount,
        array &$suggestions,
        ?array $regionPayload = null,
        bool &$emptyRegionResult = false
    ): void {
        $job = LabelOcrJob::create([
            'model_id' => $model->id,
            'scope' => $scope,
            'target_ids' => $fieldsGroup->pluck('id')->values()->all(),
            'status' => 'processing',
            'progress' => 10,
            'created_by' => $userId,
        ]);

        $disk = Storage::disk('ocr');
        $serviceConfig = $this->modelService->buildServiceConfig($model);
        $isManualRegion = $regionPayload !== null;

        try {
            $byPage = $isManualRegion
                ? collect([($regionPayload['page_no'] ?? (int) $fieldsGroup->first()->page_no) => $fieldsGroup])
                : $fieldsGroup->groupBy('page_no');
            $totalPages = max(1, $byPage->count());
            $idx = 0;

            foreach ($byPage as $pgNo => $pgFields) {
                $idx++;
                /** @var LabelOcrPage|null $page */
                $page = $pagesByNo->get((int) $pgNo);
                $preferredVariant = $regionPayload['variant'] ?? ($isManualRegion ? 'original' : null);
                if (! $isManualRegion && $model->provider === 'llamaparse') {
                    $preferredVariant = 'aligned';
                }
                $relPath = $this->resolveReocrPageImagePath(
                    $disk,
                    $form,
                    $page,
                    (int) $pgNo,
                    $preferredVariant
                );

                $pageFieldBoxes = is_array($page?->meta['field_bboxes'] ?? null) ? $page->meta['field_bboxes'] : [];

                $items = $pgFields->map(function (LabelOcrField $f) use ($template, $form, $regionPayload, $pageFieldBoxes): array {
                    $def = $this->statusService->resolveFieldView($template, $f->field_key);
                    $resolvedBbox = $def['bbox'] ?? null;
                    if ($resolvedBbox === null && is_array($pageFieldBoxes[$f->field_key] ?? null) && count($pageFieldBoxes[$f->field_key]) === 4) {
                        $nb = array_map('floatval', array_values($pageFieldBoxes[$f->field_key]));
                        if ($nb[2] > 0 && $nb[3] > 0) {
                            $resolvedBbox = [
                                (int) round($nb[0] * 1654),
                                (int) round($nb[1] * 2339),
                                max(8, (int) round($nb[2] * 1654)),
                                max(8, (int) round($nb[3] * 2339)),
                            ];
                        }
                    }

                    $item = [
                        'field_key' => $f->field_key,
                        'field_id' => $f->id,
                        'bbox' => $resolvedBbox,
                        'field_type' => $def['type'] ?? 'text_line',
                        'question' => $def['question'] ?? null,
                        'label' => $def['label'] ?? $f->field_key,
                        'table_id' => $def['table_id'] ?? null,
                        'prompt' => $def['prompt'] ?? ($def['label'] ?? $f->field_key),
                        'verbatim' => (bool) ($def['verbatim'] ?? false),
                        'pii' => $this->modelService->isFieldBlockedFromOnline($template, $f->field_key, $form->template_id),
                        'options' => $def['options'] ?? null,
                    ];

                    if ($regionPayload !== null) {
                        $item['region'] = $regionPayload['box'];
                        $item['region_image_size'] = $regionPayload['image_size'];
                        $item['crop_mode'] = 'manual_region';
                    }

                    return $item;
                })->values()->all();

                $hasStructuredFreeform = $form->template_id === 'freeform'
                    && $template !== null
                    && is_array($template->schema)
                    && ! empty($template->schema['fields']);

                $reocrPayload = [
                    'form_id' => $form->id,
                    'page_no' => (int) $pgNo,
                    'template_id' => $hasStructuredFreeform ? 'freeform_structured' : $form->template_id,
                    'model_config' => $serviceConfig,
                    'items' => $items,
                ];
                if ($form->template_id === 'freeform' && ! $hasStructuredFreeform) {
                    $reocrPayload['template_schema'] = [
                        'template_id' => 'freeform',
                        'kind' => 'freeform',
                    ];
                } elseif ($template !== null && is_array($template->schema)) {
                    $reocrPayload['template_schema'] = [
                        'template_id' => $hasStructuredFreeform ? 'freeform_structured' : $template->template_id,
                        'version' => $template->version,
                        'kind' => $hasStructuredFreeform ? 'questionnaire' : $template->kind,
                        'pages' => $template->pages,
                        'fields' => $template->schema['fields'] ?? [],
                        'rows' => $template->schema['rows'] ?? [],
                        'page_size_px' => $template->schema['page_size_px'] ?? [1654, 2339],
                    ];
                }

                $response = $this->client->reocr($reocrPayload, $disk->path($relPath), basename($relPath));

                $usageCalls = max(1, (int) ($response['usage']['calls'] ?? 1));
                $usageImages = max(1, (int) ($response['usage']['images'] ?? 1));
                $this->modelService->recordUsage($model->id, $usageCalls, $usageImages);

                $resultsByKey = collect($response['results'] ?? [])
                    ->filter(fn ($r) => is_array($r) && ! empty($r['field_key']))
                    ->keyBy('field_key');

                $detectedPageBboxes = [];

                foreach ($pgFields as $field) {
                    $resData = $resultsByKey->get($field->field_key);
                    if (! is_array($resData)) {
                        continue;
                    }

                    if (is_array($resData['bbox_norm'] ?? null) && count($resData['bbox_norm']) === 4) {
                        $bn = array_map('floatval', array_values($resData['bbox_norm']));
                        if ($bn[2] > 0 && $bn[3] > 0) {
                            $detectedPageBboxes[$field->field_key] = $bn;
                        }
                    } elseif (
                        $isManualRegion
                        && is_array($regionPayload['image_size'] ?? null)
                        && (int) ($regionPayload['image_size'][0] ?? 0) > 0
                        && (int) ($regionPayload['image_size'][1] ?? 0) > 0
                    ) {
                        $iw = (float) $regionPayload['image_size'][0];
                        $ih = (float) $regionPayload['image_size'][1];
                        [$rx, $ry, $rw, $rh] = $regionPayload['box'];
                        $detectedPageBboxes[$field->field_key] = [
                            round(max(0.0, min(0.99, $rx / $iw)), 5),
                            round(max(0.0, min(0.99, $ry / $ih)), 5),
                            round(max(0.005, min(1.0, $rw / $iw)), 5),
                            round(max(0.005, min(1.0, $rh / $ih)), 5),
                        ];
                    }

                    $newText = array_key_exists('text', $resData)
                        ? UnicodeNormalizer::nfc((string) $resData['text'])
                        : '';
                    $newConf = isset($resData['conf']) ? (float) $resData['conf'] : null;
                    $newWords = is_array($resData['words'] ?? null) ? $resData['words'] : null;
                    if ($model->provider === 'llamaparse' && is_array($newWords)) {
                        foreach ($newWords as &$word) {
                            if (isset($word['grounding'])) {
                                $word['variant'] = $relPath === $page?->aligned_path ? 'aligned' : 'original';
                            }
                        }
                        unset($word);
                    }
                    $latencyMs = isset($resData['latency_ms']) ? (int) $resData['latency_ms'] : null;

                    $resultModel = LabelOcrResult::create([
                        'job_id' => $job->id,
                        'field_id' => $field->id,
                        'text' => $newText,
                        'conf' => $newConf,
                        'words' => $newWords,
                        'latency_ms' => $latencyMs,
                    ]);

                    $hasHumanEdit = $field->status === 'approved' || $field->events->isNotEmpty();

                    if ($isManualRegion) {
                        if (trim($newText) === '' && trim((string) ($field->value ?? '')) !== '') {
                            $emptyRegionResult = true;
                            continue;
                        }

                        $oldVal = $field->value;
                        $field->value = $newText;
                        $field->value_delta = null;
                        $field->ocr_conf = $newConf;
                        $field->words = $newWords;
                        if (is_array($resData['ink_ratios'] ?? null)) {
                            $field->ink_ratios = $resData['ink_ratios'];
                        }
                        $field->ocr_model_id = $model->id;
                        $field->status = $hasHumanEdit ? 'edited' : 'pending';
                        $field->reviewed_by = null;
                        $field->reviewed_at = null;
                        $field->save();

                        LabelOcrFieldEvent::create([
                            'field_id' => $field->id,
                            'user_id' => $userId,
                            'action' => 'ocr',
                            'old_value' => $oldVal,
                            'new_value' => $newText,
                            'meta' => [
                                'model_id' => $model->id,
                                'reocr' => true,
                                'manual_region' => true,
                                'variant' => $regionPayload['variant'],
                                'region' => $regionPayload['box'],
                                'result_id' => $resultModel->id,
                            ],
                        ]);
                        $updatedCount++;
                        continue;
                    }

                    if (! $hasHumanEdit) {
                        $oldVal = $field->value;
                        $field->value = $newText;
                        $field->value_delta = null;
                        $field->ocr_conf = $newConf;
                        $field->words = $newWords;
                        if (is_array($resData['ink_ratios'] ?? null)) {
                            $field->ink_ratios = $resData['ink_ratios'];
                        }
                        $field->ocr_model_id = $model->id;
                        $field->status = 'pending';
                        $field->reviewed_by = null;
                        $field->reviewed_at = null;
                        $field->save();

                        LabelOcrFieldEvent::create([
                            'field_id' => $field->id,
                            'user_id' => $userId,
                            'action' => 'ocr',
                            'old_value' => $oldVal,
                            'new_value' => $newText,
                            'meta' => [
                                'model_id' => $model->id,
                                'reocr' => true,
                                'result_id' => $resultModel->id,
                            ],
                        ]);
                        $updatedCount++;
                    } else {
                        if ($model->provider === 'llamaparse' && $field->ocr_model_id == $model->id
                            && $newText === (string) $field->value && ! empty($newWords[0]['grounding'])) {
                            $field->words = $newWords;
                            $field->save();
                        }
                        $suggestions[] = [
                            'field_id' => $field->id,
                            'field_key' => $field->field_key,
                            'result_id' => $resultModel->id,
                            'text' => $newText,
                            'conf' => $newConf,
                            'model_id' => $model->id,
                            'model_name' => $model->name,
                        ];
                    }
                }

                if ($page !== null && ! empty($detectedPageBboxes)) {
                    $meta = is_array($page->meta) ? $page->meta : [];
                    $existingBoxes = is_array($meta['field_bboxes'] ?? null) ? $meta['field_bboxes'] : [];
                    $meta['field_bboxes'] = array_merge($existingBoxes, $detectedPageBboxes);
                    $meta['bbox_source'] = 'scan';
                    $meta['is_real_scan'] = true;
                    $page->meta = $meta;
                    $page->save();
                }

                $job->update(['progress' => (int) min(95, round(($idx / $totalPages) * 90))]);
            }

            $job->update(['status' => 'completed', 'progress' => 100, 'error' => null]);
        } catch (OcrServiceException $e) {
            $job->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            throw $e;
        }
    }

    private function resolveReocrPageImagePath(
        mixed $disk,
        LabelOcrForm $form,
        ?LabelOcrPage $page,
        int $pageNo,
        ?string $preferredVariant = null
    ): string {
        if ($preferredVariant === 'aligned' && ! empty($page?->aligned_path) && $disk->exists($page->aligned_path)) {
            return $page->aligned_path;
        }

        $origPng = is_array($page?->meta) && is_string($page->meta['original_png_path'] ?? null)
            ? $page->meta['original_png_path']
            : null;
        if ($origPng !== null && $origPng !== '' && $disk->exists($origPng)) {
            return $origPng;
        }

        $origPath = $page?->original_path;
        $isOriginalPdf = is_string($origPath) && strtolower(pathinfo($origPath, PATHINFO_EXTENSION)) === 'pdf';
        if (! $isOriginalPdf && is_string($origPath) && $origPath !== '' && $disk->exists($origPath)) {
            return $origPath;
        }

        if ($page !== null && $isOriginalPdf && $disk->exists($origPath)) {
            try {
                $pngBytes = $this->client->renderPdfPage($disk->path($origPath), $pageNo, basename($origPath));
                if ($pngBytes !== '') {
                    $renderedPath = "originals/{$form->id}/page_{$pageNo}_{$page->id}.png";
                    $disk->put($renderedPath, $pngBytes);
                    $meta = is_array($page->meta) ? $page->meta : [];
                    $meta['original_png_path'] = $renderedPath;
                    $page->meta = $meta;
                    $page->save();

                    return $renderedPath;
                }
            } catch (OcrServiceException) {
                // Rơi về aligned_path nếu không render được PDF
            }
        }

        $fallback = $page?->aligned_path ?: $origPath;
        if (is_string($fallback) && $fallback !== '' && $disk->exists($fallback)) {
            return $fallback;
        }

        throw new OcrServiceException("Không tìm thấy ảnh trang {$pageNo} trên đĩa lưu trữ.");
    }

    /**
     * Chuẩn hóa NFC cho các đoạn văn bản trong Quill Delta mà không làm mất khoảng trắng/xuống dòng.
     */
    private function normalizeDelta(?array $delta): ?array
    {
        if ($delta === null || ! is_array($delta['ops'] ?? null)) {
            return null;
        }

        $ops = [];
        foreach ($delta['ops'] as $op) {
            if (! is_array($op) || ! array_key_exists('insert', $op) || ! is_string($op['insert'])) {
                return null;
            }
            $cleanOp = ['insert' => UnicodeNormalizer::nfc($op['insert'])];
            if (isset($op['attributes']) && is_array($op['attributes']) && $op['attributes'] !== []) {
                $cleanOp['attributes'] = $op['attributes'];
            }
            $ops[] = $cleanOp;
        }

        return ['ops' => $ops];
    }

    /**
     * Chỉ trả về Quill Delta đã lưu nếu mọi op đều hợp lệ và khớp nguyên văn với giá trị trường
     * (tự phục hồi các bản ghi từng bị TrimStrings/ConvertEmptyStringsToNull làm rụng dấu cách).
     */
    private function sanitizeStoredDelta(?array $delta, ?string $expectedValue): ?array
    {
        if ($delta === null || ! is_array($delta['ops'] ?? null) || $delta['ops'] === []) {
            return null;
        }

        $joined = '';
        foreach ($delta['ops'] as $op) {
            if (! is_array($op) || ! array_key_exists('insert', $op) || ! is_string($op['insert'])) {
                return null;
            }
            $joined .= $op['insert'];
        }

        $deltaText = UnicodeNormalizer::nfc(preg_replace('/\n$/', '', $joined) ?? $joined);
        $expected = UnicodeNormalizer::nfc((string) ($expectedValue ?? ''));

        return $deltaText === $expected ? $delta : null;
    }
}
