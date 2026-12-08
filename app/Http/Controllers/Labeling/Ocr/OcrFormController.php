<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Jobs\Ocr\ProcessOcrPage;
use App\Models\Labeling\Ocr\LabelOcrBatch;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrDynamicFormParser;
use App\Services\Ocr\OcrModelService;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrStructuredFormService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class OcrFormController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrServiceClient $client,
        private readonly OcrModelService $modelService,
        private readonly OcrDynamicFormParser $dynamicParser,
        private readonly OcrStructuredFormService $structuredForms
    ) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);
        $lowConfThreshold = (float) config('services.ocr.low_conf_threshold', 0.8);

        $templates = LabelOcrTemplate::query()
            ->orderBy('template_id')
            ->orderByDesc('id')
            ->get()
            ->unique('template_id')
            ->values();

        if (! $canViewPii) {
            $templates = $templates
                ->reject(fn (LabelOcrTemplate $tpl) => $this->permissions->isRosterTemplate($tpl->template_id, $tpl->kind))
                ->values();
        }

        $baseQuery = $this->buildFilteredFormQuery($request, $user);
        $statusCounts = $this->computeStatusCounts($baseQuery);

        $query = (clone $baseQuery)
            ->with(['batch', 'creator'])
            ->withCount([
                'pages',
                'fields',
                'fields as approved_fields_count' => fn ($q) => $q->where('status', 'approved'),
                'fields as reviewed_fields_count' => fn ($q) => $q->whereIn('status', ['approved', 'edited']),
                'fields as low_conf_fields_count' => fn ($q) => $q
                    ->whereNotNull('ocr_conf')
                    ->where('ocr_conf', '<', $lowConfThreshold)
                    ->where('status', '!=', 'approved'),
                'marks as red_marks_count' => fn ($q) => $q->where('color', 'red')->whereNull('resolved_at'),
            ]);

        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            if ($status === 'pending') {
                $query->whereIn('status', ['pending', 'processing']);
            } else {
                $query->where('status', $status);
            }
        }

        $forms = $query->latest()->paginate(20)->withQueryString();
        $serviceHealthy = $this->client->isHealthy();
        $activeJobsCount = $this->countVisibleActiveJobs($user, $canViewPii);
        $progressJobs = $this->fetchProgressJobs($user, $canViewPii, 20);
        [$recentJobs, $hiddenQueuedCount] = $this->selectSidebarJobs($progressJobs, 6);
        $enabledModels = LabelOcrModel::query()
            ->where('enabled', true)
            ->orderBy('kind')
            ->orderBy('name')
            ->get();

        // Gắn thông tin phiếu + lỗi gần nhất để bảng & danh sách tác vụ dễ hiểu hơn
        $recentPageIds = $recentJobs
            ->where('scope', 'page')
            ->flatMap(fn (LabelOcrJob $j) => is_array($j->target_ids) ? $j->target_ids : [])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $pagesWithForms = $recentPageIds->isNotEmpty()
            ? LabelOcrPage::query()
                ->with('form:id,code,template_id,meta')
                ->whereIn('id', $recentPageIds)
                ->get()
                ->keyBy('id')
            : collect();

        $jobFormLinks = [];
        foreach ($recentJobs as $job) {
            if ($job->scope !== 'page' || ! is_array($job->target_ids)) {
                continue;
            }
            foreach ($job->target_ids as $pid) {
                $pg = $pagesWithForms->get((int) $pid);
                if ($pg?->form !== null) {
                    if ($this->permissions->isRosterTemplate($pg->form->template_id) && ! $canViewPii) {
                        continue;
                    }
                    $jobFormLinks[$job->id] = [
                        'id' => $pg->form->id,
                        'label' => $pg->form->code ?: ($pg->form->meta['source_filename'] ?? ('#OCR-' . $pg->form->id)),
                        'url' => route('labeler.ocr.forms.show', $pg->form->id),
                    ];
                    break;
                }
            }
        }

        $visibleFormIds = $forms->getCollection()->pluck('id')->all();
        $formErrors = [];
        $formJobProgress = [];
        $latestPageJobs = collect();
        if (! empty($visibleFormIds)) {
            $visiblePageMap = LabelOcrPage::query()
                ->whereIn('form_id', $visibleFormIds)
                ->pluck('form_id', 'id');

            $latestPageJobs = LabelOcrJob::query()
                ->where('scope', 'page')
                ->orderByDesc('id')
                ->take(100)
                ->get();

            foreach ($latestPageJobs as $pj) {
                foreach ((array) ($pj->target_ids ?? []) as $pid) {
                    $fid = $visiblePageMap->get((int) $pid);
                    if ($fid === null) {
                        continue;
                    }
                    $existing = $formJobProgress[$fid] ?? null;
                    $shouldReplace = $existing === null
                        || ($pj->status === 'processing' && $existing['status'] !== 'processing')
                        || ($pj->status === 'queued' && ! in_array($existing['status'], ['processing', 'queued'], true));
                    if ($shouldReplace) {
                        $formJobProgress[$fid] = [
                            'job_id' => $pj->id,
                            'status' => $pj->status,
                            'progress' => (int) $pj->progress,
                            'stage' => $pj->status === 'queued' ? 'Đang chờ hàng đợi...' : ($pj->status === 'processing' ? 'Đang xử lý OCR...' : null),
                            'pages_done' => 0,
                            'total_pages' => 0,
                            'error' => $pj->error,
                        ];
                    }
                    if ($pj->status === 'failed' && ! empty($pj->error) && ! isset($formErrors[$fid])) {
                        $formErrors[$fid] = (string) $pj->error;
                    }
                }
            }
        }

        $processingJobIds = collect($recentJobs)
            ->merge($latestPageJobs)
            ->filter(fn (LabelOcrJob $j) => $j->status === 'processing')
            ->pluck('id')
            ->unique()
            ->values()
            ->all();

        $liveProgressMap = ! empty($processingJobIds)
            ? $this->client->getJobsProgress($processingJobIds)
            : [];

        $jobLiveMeta = [];
        foreach ($recentJobs as $rj) {
            if ($rj->status !== 'processing') {
                continue;
            }
            $live = $liveProgressMap[(string) $rj->id] ?? null;
            if (is_array($live)) {
                $jobLiveMeta[$rj->id] = [
                    'progress' => max((int) $rj->progress, (int) ($live['progress'] ?? 0)),
                    'stage' => (string) ($live['stage'] ?? 'Đang xử lý OCR...'),
                    'pages_done' => (int) ($live['pages_done'] ?? 0),
                    'total_pages' => (int) ($live['total_pages'] ?? 0),
                ];
            }
        }

        foreach ($formJobProgress as $fid => $info) {
            if (($info['status'] ?? '') !== 'processing') {
                continue;
            }
            $jid = (int) ($info['job_id'] ?? 0);
            $live = $liveProgressMap[(string) $jid] ?? null;
            if (is_array($live)) {
                $formJobProgress[$fid]['progress'] = max((int) $info['progress'], (int) ($live['progress'] ?? 0));
                if (! empty($live['stage'])) {
                    $formJobProgress[$fid]['stage'] = (string) $live['stage'];
                }
                $formJobProgress[$fid]['pages_done'] = (int) ($live['pages_done'] ?? 0);
                $formJobProgress[$fid]['total_pages'] = (int) ($live['total_pages'] ?? 0);
            }
        }

        $uploadDefaults = $this->modelService->getUploadDefaults($user?->id);
        if (! $canViewPii && $uploadDefaults['template_id'] !== 'auto' && $this->permissions->isRosterTemplate($uploadDefaults['template_id'])) {
            $uploadDefaults['template_id'] = 'auto';
        }
        $isAdmin = $this->permissions->canManageModels($user);

        return view('labeling.ocr.index', compact(
            'forms',
            'templates',
            'statusCounts',
            'canViewPii',
            'serviceHealthy',
            'activeJobsCount',
            'enabledModels',
            'recentJobs',
            'hiddenQueuedCount',
            'jobFormLinks',
            'formErrors',
            'formJobProgress',
            'jobLiveMeta',
            'uploadDefaults',
            'isAdmin'
        ));
    }

    public function upload(Request $request)
    {
        $validated = $request->validate([
            'files' => 'required|array|min:1|max:50',
            'files.*' => [
                'file',
                'max:20480',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        $fail('Tệp tải lên không hợp lệ.');

                        return;
                    }
                    $clientExt = strtolower((string) $value->getClientOriginalExtension());
                    if (in_array($clientExt, ['md', 'markdown'], true)) {
                        $realPath = (string) $value->getRealPath();
                        $raw = ($realPath !== '' && is_file($realPath)) ? (string) file_get_contents($realPath) : '';
                        if (! $this->dynamicParser->isValidUtf8MarkdownContent($raw)) {
                            $fail('Tệp Markdown phải là văn bản UTF-8 hợp lệ và không rỗng.');
                        }

                        return;
                    }

                    $mimeCheck = Validator::make(['f' => $value], ['f' => 'mimes:png,jpg,jpeg,webp,pdf']);
                    if ($mimeCheck->fails()) {
                        $fail('Tệp tải lên phải là ảnh (PNG, JPG, WEBP), PDF hoặc Markdown (.md).');
                    }
                },
            ],
            'template_hint' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9_-]*$/i'],
            'model_id' => 'nullable|integer|exists:label_ocr_models,id',
            'batch_name' => 'nullable|string|max:255',
        ]);

        $user = Auth::user();
        $templateHint = isset($validated['template_hint']) && $validated['template_hint'] !== '' && $validated['template_hint'] !== 'auto'
            ? (string) $validated['template_hint']
            : null;

        if ($templateHint !== null && $this->permissions->isRosterTemplate($templateHint) && ! $this->permissions->canViewPii($user)) {
            abort(403, 'Bạn không có quyền tải lên danh sách chứa thông tin cá nhân.');
        }

        $uploadedFiles = $request->file('files');
        $hasNonMarkdownFiles = collect($uploadedFiles)->contains(
            static fn (UploadedFile $f) => ! in_array(strtolower((string) $f->getClientOriginalExtension()), ['md', 'markdown'], true)
        );

        $modelId = isset($validated['model_id']) ? (int) $validated['model_id'] : null;
        if ($modelId !== null) {
            $chosenModel = LabelOcrModel::find($modelId);
            if ($chosenModel === null || ! $chosenModel->enabled) {
                abort(422, 'Mô hình OCR được chọn hiện đang tắt.');
            }
            if ($hasNonMarkdownFiles && in_array($chosenModel->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($chosenModel)) {
                abort(422, 'Mô hình Online được chọn chưa có API key.');
            }
        } elseif ($hasNonMarkdownFiles) {
            $defaultModel = $this->modelService->resolveDefaultModel(
                $templateHint,
                userId: $user?->id
            );
            if ($defaultModel === null) {
                abort(422, OcrModelService::NO_ENABLED_MODEL_MESSAGE);
            }
            if (in_array($defaultModel->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($defaultModel)) {
                abort(422, "Mô hình mặc định \"{$defaultModel->name}\" chưa có API key. Vui lòng nhập API key hoặc bật mô hình khác tại mục Mô hình OCR.");
            }
        }

        $batch = LabelOcrBatch::create([
            'name' => $validated['batch_name'] ?? ('Đợt nhập ' . now()->format('d/m/Y H:i')),
            'created_by' => $user?->id,
        ]);

        $initialTemplateId = $templateHint ?? 'auto';
        $latestTpl = $templateHint
            ? LabelOcrTemplate::query()->where('template_id', $templateHint)->orderByDesc('id')->first()
            : null;
        $initialVersion = $latestTpl?->version ?? '1.0';

        $disk = Storage::disk('ocr');
        $queueConnection = (string) config('services.ocr.queue_connection', 'database');
        $queueName = (string) config('services.ocr.queue_name', 'ocr');

        $createdForms = [];
        $createdJobs = [];

        foreach ($uploadedFiles as $index => $uploadedFile) {
            $clientExt = strtolower((string) $uploadedFile->getClientOriginalExtension());
            if (in_array($clientExt, ['md', 'markdown'], true)) {
                [$mdForm, $mdJob] = $this->structuredForms->ingestMarkdownUpload(
                    $uploadedFile,
                    $batch,
                    $disk,
                    $templateHint,
                    $latestTpl,
                    $initialVersion,
                    $index,
                    $user?->id
                );
                $createdForms[] = [
                    'id' => $mdForm->id,
                    'status' => $mdForm->status,
                    'filename' => $uploadedFile->getClientOriginalName(),
                ];
                $createdJobs[] = $mdJob->id;
                continue;
            }

            // Không tin phần mở rộng do client gửi (vd. "x.php" chứa nội dung PNG vẫn qua rule mimes)
            $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'pdf'];
            $ext = strtolower((string) ($uploadedFile->guessExtension() ?: ''));
            if (! in_array($ext, $allowedExt, true)) {
                $ext = in_array($clientExt, $allowedExt, true) ? $clientExt : 'png';
            }
            $storedName = Str::uuid()->toString() . '.' . $ext;
            $storedPath = $disk->putFileAs("uploads/{$batch->id}", $uploadedFile, $storedName);

            $form = LabelOcrForm::create([
                'batch_id' => $batch->id,
                'template_id' => $initialTemplateId,
                'template_version' => $initialVersion,
                'status' => 'pending',
                'created_by' => $user?->id,
                'meta' => [
                    'source_filename' => $uploadedFile->getClientOriginalName(),
                    'upload_order' => $index + 1,
                ],
            ]);

            $page = LabelOcrPage::create([
                'form_id' => $form->id,
                'page_no' => 1,
                'original_path' => $storedPath,
                'status' => 'pending',
                'needs_assignment' => false,
                'meta' => [
                    'filename' => $uploadedFile->getClientOriginalName(),
                ],
            ]);

            $ocrJob = LabelOcrJob::create([
                'model_id' => $modelId,
                'scope' => 'page',
                'target_ids' => [$page->id],
                'status' => 'queued',
                'progress' => 0,
                'created_by' => $user?->id,
            ]);

            ProcessOcrPage::dispatch($ocrJob->id, $form->id, $page->id, $templateHint, $modelId)
                ->onConnection($queueConnection)
                ->onQueue($queueName);

            $createdForms[] = [
                'id' => $form->id,
                'status' => $form->status,
                'filename' => $uploadedFile->getClientOriginalName(),
            ];
            $createdJobs[] = $ocrJob->id;
        }

        $msg = $hasNonMarkdownFiles
            ? 'Đã tiếp nhận ' . count($createdForms) . ' tệp vào hàng đợi xử lý OCR.'
            : 'Đã đọc ' . count($createdForms) . ' tệp Markdown và tự động tạo biểu mẫu đối soát.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $msg,
                'batch_id' => $batch->id,
                'forms' => $createdForms,
                'job_ids' => $createdJobs,
            ], 201);
        }

        return redirect()
            ->route('labeler.ocr.index')
            ->with('success', $msg);
    }

    public function retry(Request $request, LabelOcrForm $form)
    {
        $user = Auth::user();
        if ($this->permissions->isRosterTemplate($form->template_id) && ! $this->permissions->canViewPii($user)) {
            abort(403, 'Bạn không có quyền thao tác trên danh sách chứa thông tin cá nhân.');
        }

        if ($this->modelService->resolveDefaultModel($form->template_id, userId: $form->created_by) === null) {
            if ($request->expectsJson()) {
                abort(422, OcrModelService::NO_ENABLED_MODEL_MESSAGE);
            }

            return back()->with('warning', OcrModelService::NO_ENABLED_MODEL_MESSAGE);
        }

        $pages = $form->pages()->where('status', 'error')->get();
        if ($pages->isEmpty()) {
            $pages = $form->pages()->get();
        }

        $queueConnection = (string) config('services.ocr.queue_connection', 'database');
        $queueName = (string) config('services.ocr.queue_name', 'ocr');
        $templateHint = $form->template_id !== 'auto' ? $form->template_id : null;
        $dispatched = 0;

        $form->update(['status' => 'pending']);

        foreach ($pages as $page) {
            $page->update(['status' => 'pending']);
            $ocrJob = LabelOcrJob::create([
                'scope' => 'page',
                'target_ids' => [$page->id],
                'status' => 'queued',
                'progress' => 0,
                'created_by' => $user?->id,
            ]);

            ProcessOcrPage::dispatch($ocrJob->id, $form->id, $page->id, $templateHint, null)
                ->onConnection($queueConnection)
                ->onQueue($queueName);
            $dispatched++;
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Đã đưa lại {$dispatched} trang vào hàng đợi xử lý OCR.",
            ]);
        }

        return redirect()
            ->back()
            ->with('success', "Đã đưa lại {$dispatched} trang vào hàng đợi xử lý OCR.");
    }

    public function destroy(Request $request, LabelOcrForm $form)
    {
        $user = Auth::user();
        if ($this->permissions->isRosterTemplate($form->template_id) && ! $this->permissions->canViewPii($user)) {
            abort(403, 'Bạn không có quyền xóa danh sách chứa thông tin cá nhân.');
        }

        $label = $form->code ?: ('#OCR-' . $form->id);
        $this->deleteFormWithFiles($form);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Đã xóa phiếu {$label}.",
            ]);
        }

        return redirect()
            ->route('labeler.ocr.index')
            ->with('success', "Đã xóa phiếu {$label}.");
    }

    public function bulkDestroy(Request $request)
    {
        $validated = $request->validate([
            'form_ids' => 'required|array|min:1',
            'form_ids.*' => 'integer',
        ]);

        $user = Auth::user();
        $forms = $this->permissions
            ->scopeVisibleForms(LabelOcrForm::query(), $user)
            ->whereIn('id', $validated['form_ids'])
            ->get();

        $deleted = 0;
        foreach ($forms as $form) {
            $this->deleteFormWithFiles($form);
            $deleted++;
        }

        $message = $deleted > 0
            ? "Đã xóa {$deleted} phiếu khảo sát."
            : 'Không có phiếu hợp lệ để xóa.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => $deleted > 0,
                'deleted_count' => $deleted,
                'message' => $message,
            ], $deleted > 0 ? 200 : 422);
        }

        return redirect()
            ->route('labeler.ocr.index')
            ->with($deleted > 0 ? 'success' : 'error', $message);
    }

    public function destroyJob(Request $request, LabelOcrJob $job)
    {
        $user = Auth::user();
        foreach ($this->resolveJobForms($job) as $relatedForm) {
            if (! $this->permissions->canAccessForm($user, $relatedForm)) {
                abort(403, 'Bạn không có quyền xóa tác vụ thuộc danh sách chứa thông tin cá nhân.');
            }
        }

        $jobId = $job->id;
        $job->delete();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Đã xóa tác vụ #{$jobId} khỏi danh sách hàng đợi.",
            ]);
        }

        return redirect()
            ->route('labeler.ocr.index')
            ->with('success', "Đã xóa tác vụ #{$jobId}.");
    }

    public function progress(Request $request): JsonResponse
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);
        $lowConfThreshold = (float) config('services.ocr.low_conf_threshold', 0.8);

        $jobs = $this->fetchProgressJobs($user, $canViewPii, 25);

        $pageIds = $jobs
            ->where('scope', 'page')
            ->flatMap(fn (LabelOcrJob $j) => is_array($j->target_ids) ? $j->target_ids : [])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $pageToFormId = $pageIds->isNotEmpty()
            ? LabelOcrPage::query()->whereIn('id', $pageIds)->pluck('form_id', 'id')
            : collect();

        $requestedFormIds = collect(explode(',', (string) $request->query('form_ids', '')))
            ->map(static fn (string $raw) => (int) trim($raw))
            ->filter(static fn (int $id) => $id > 0)
            ->unique()
            ->take(50)
            ->values()
            ->all();

        $allFormIds = collect($requestedFormIds)
            ->merge($pageToFormId->values()->map(static fn ($id) => (int) $id))
            ->unique()
            ->values()
            ->all();

        $formsById = ! empty($allFormIds)
            ? $this->permissions
                ->scopeVisibleForms(LabelOcrForm::query(), $user)
                ->whereIn('id', $allFormIds)
                ->withCount([
                    'pages',
                    'fields',
                    'fields as approved_fields_count' => fn ($q) => $q->where('status', 'approved'),
                    'fields as reviewed_fields_count' => fn ($q) => $q->whereIn('status', ['approved', 'edited']),
                    'fields as low_conf_fields_count' => fn ($q) => $q
                        ->whereNotNull('ocr_conf')
                        ->where('ocr_conf', '<', $lowConfThreshold)
                        ->where('status', '!=', 'approved'),
                    'marks as red_marks_count' => fn ($q) => $q->where('color', 'red')->whereNull('resolved_at'),
                ])
                ->get()
                ->keyBy('id')
            : collect();

        $processingIds = $jobs
            ->filter(fn (LabelOcrJob $j) => $j->status === 'processing')
            ->pluck('id')
            ->all();
        $liveMap = ! empty($processingIds) ? $this->client->getJobsProgress($processingIds) : [];

        $formErrorsByFormId = [];
        $serializedJobs = $jobs->map(function (LabelOcrJob $j) use ($pageToFormId, $formsById, $liveMap, &$formErrorsByFormId): array {
            $formSummary = null;
            $restricted = false;
            if ($j->scope === 'page' && is_array($j->target_ids)) {
                foreach ($j->target_ids as $pid) {
                    $fid = $pageToFormId->get((int) $pid);
                    if ($fid === null) {
                        continue;
                    }
                    $form = $formsById->get((int) $fid);
                    if ($form !== null) {
                        $formSummary = $this->serializeFormSummary($form);
                        if ($j->status === 'failed' && ! empty($j->error) && ! isset($formErrorsByFormId[$form->id])) {
                            $formErrorsByFormId[$form->id] = (string) $j->error;
                        }
                    } else {
                        $restricted = true;
                    }
                    break;
                }
            }

            $isProcessing = $j->status === 'processing';
            $live = $isProcessing ? ($liveMap[(string) $j->id] ?? null) : null;
            $progress = $isProcessing
                ? (is_array($live) ? max((int) $j->progress, (int) ($live['progress'] ?? 0)) : (int) $j->progress)
                : ($j->status === 'completed' ? 100 : ($j->status === 'queued' ? 0 : (int) $j->progress));
            $stage = $isProcessing && is_array($live) && ! empty($live['stage'])
                ? (string) $live['stage']
                : ($j->status === 'queued' ? 'Đang chờ hàng đợi...' : ($isProcessing ? 'Đang xử lý OCR...' : null));

            return [
                'id' => $j->id,
                'scope' => $j->scope,
                'status' => $j->status,
                'progress' => $progress,
                'stage' => $stage,
                'pages_done' => $isProcessing && is_array($live) ? (int) ($live['pages_done'] ?? 0) : 0,
                'total_pages' => $isProcessing && is_array($live) ? (int) ($live['total_pages'] ?? 0) : 0,
                'error' => $restricted ? null : $j->error,
                'form' => $formSummary,
                'delete_url' => $restricted ? null : route('labeler.ocr.jobs.destroy', $j->id),
                'updated_at' => $j->updated_at?->toIso8601String(),
            ];
        })->values();

        $serializedForms = [];
        foreach ($requestedFormIds as $rfid) {
            $form = $formsById->get($rfid);
            if ($form !== null) {
                $serializedForms[(string) $rfid] = $this->serializeFormSummary(
                    $form,
                    $formErrorsByFormId[$rfid] ?? null
                );
            }
        }

        $activeCount = $this->countVisibleActiveJobs($user, $canViewPii);
        $statusCounts = $this->computeStatusCounts($this->buildFilteredFormQuery($request, $user));

        return response()->json([
            'success' => true,
            'active_count' => $activeCount,
            'status_counts' => $statusCounts,
            'forms' => $serializedForms,
            'jobs' => $serializedJobs,
        ]);
    }

    public function saveUploadDefaults(Request $request)
    {
        $validated = $request->validate([
            'template_id' => 'required|string|max:64',
            'model_id' => 'nullable|integer|exists:label_ocr_models,id',
            'apply_global' => 'nullable|boolean',
        ]);

        $user = Auth::user();
        $templateId = trim((string) $validated['template_id']);
        if (! in_array($templateId, ['auto', 'freeform'], true)) {
            $tpl = LabelOcrTemplate::query()
                ->where('template_id', $templateId)
                ->orderByDesc('id')
                ->first();
            if ($tpl === null) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Mẫu phiếu được chọn không tồn tại.'], 422);
                }

                return redirect()->back()->with('error', 'Mẫu phiếu được chọn không tồn tại.');
            }
            if ($this->permissions->isRosterTemplate($tpl->template_id, $tpl->kind) && ! $this->permissions->canViewPii($user)) {
                abort(403, 'Bạn không có quyền đặt mặc định sang mẫu chứa thông tin cá nhân.');
            }
        }

        $modelId = isset($validated['model_id']) ? (int) $validated['model_id'] : null;
        if ($modelId !== null) {
            $chosenModel = LabelOcrModel::find($modelId);
            if (! $this->modelService->isModelUsable($chosenModel)) {
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => 'Mô hình OCR được chọn hiện đang tắt hoặc bị khóa.'], 422);
                }

                return redirect()->back()->with('error', 'Mô hình OCR được chọn hiện đang tắt hoặc bị khóa.');
            }
        }

        $saveGlobal = $request->boolean('apply_global') && $this->permissions->canManageModels($user);
        $saved = $this->modelService->saveUploadDefaults($user?->id, $templateId, $modelId, $saveGlobal);

        $msg = $saved['is_custom']
            ? ($saveGlobal ? 'Đã lưu mặc định chung cho Loại phiếu & Mô hình OCR.' : 'Đã lưu mặc định riêng của bạn cho Loại phiếu & Mô hình OCR.')
            : ($saveGlobal ? 'Đã đặt lại mặc định chung về Tự nhận diện.' : 'Đã đặt lại mặc định về Tự nhận diện.');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'defaults' => $saved,
                'scope' => $saveGlobal ? 'global' : 'user',
                'message' => $msg,
            ]);
        }

        return redirect()->back()->with('success', $msg);
    }

    private function buildFilteredFormQuery(Request $request, ?\App\Models\User $user)
    {
        $baseQuery = $this->permissions->scopeVisibleForms(LabelOcrForm::query(), $user);

        if ($request->filled('template_id')) {
            $baseQuery->where('template_id', (string) $request->input('template_id'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $baseQuery->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('surveyor', 'like', "%{$search}%")
                    ->orWhere('template_id', 'like', "%{$search}%");
            });
        }

        return $baseQuery;
    }

    /**
     * @return array{all: int, pending: int, ready: int, needs_review: int, approved: int, error: int}
     */
    private function computeStatusCounts($baseQuery): array
    {
        $rawCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'all' => (int) $rawCounts->sum(),
            'pending' => (int) ($rawCounts['pending'] ?? 0) + (int) ($rawCounts['processing'] ?? 0),
            'ready' => (int) ($rawCounts['ready'] ?? 0),
            'needs_review' => (int) ($rawCounts['needs_review'] ?? 0),
            'approved' => (int) ($rawCounts['approved'] ?? 0),
            'error' => (int) ($rawCounts['error'] ?? 0),
        ];
    }

    private function countVisibleActiveJobs(?\App\Models\User $user, bool $canViewPii): int
    {
        if ($canViewPii) {
            return LabelOcrJob::query()
                ->whereIn('status', ['queued', 'processing'])
                ->count();
        }

        return LabelOcrJob::query()
            ->whereIn('status', ['queued', 'processing'])
            ->get(['id', 'scope', 'target_ids'])
            ->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))
            ->count();
    }

    /**
     * Lấy đầy đủ các tác vụ đang xử lý/chờ (lên tới 60 tác vụ cho batch lớn) kèm các tác vụ vừa hoàn tất/lỗi.
     *
     * @return Collection<int, LabelOcrJob>
     */
    private function fetchProgressJobs(?\App\Models\User $user, bool $canViewPii, int $finishedLimit = 25): Collection
    {
        $cols = ['id', 'scope', 'target_ids', 'status', 'progress', 'error', 'updated_at'];

        $processingJobs = LabelOcrJob::query()
            ->where('status', 'processing')
            ->orderBy('id')
            ->take($canViewPii ? 20 : 60)
            ->get($cols);

        $queuedJobs = LabelOcrJob::query()
            ->where('status', 'queued')
            ->orderBy('id')
            ->take($canViewPii ? 60 : 120)
            ->get($cols);

        $finishedJobs = LabelOcrJob::query()
            ->whereIn('status', ['completed', 'failed'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->take($canViewPii ? $finishedLimit : $finishedLimit * 3)
            ->get($cols);

        if (! $canViewPii) {
            $processingJobs = $processingJobs->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))->values();
            $queuedJobs = $queuedJobs->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))->values();
            $finishedJobs = $finishedJobs->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))->values();
        }

        return $processingJobs
            ->take(20)
            ->concat($queuedJobs->take(60))
            ->concat($finishedJobs->take($finishedLimit))
            ->unique('id')
            ->values();
    }

    /**
     * Chọn tối đa $limit tác vụ hiển thị trong khung "Hàng đợi gần đây":
     * luôn ưu tiên tác vụ đang chạy, kế đến tác vụ vừa xong/lỗi và lượt chờ kế tiếp.
     *
     * @param  Collection<int, LabelOcrJob>  $jobs
     * @return array{0: Collection<int, LabelOcrJob>, 1: int}
     */
    private function selectSidebarJobs(Collection $jobs, int $limit = 6): array
    {
        $processing = $jobs->where('status', 'processing')->values();
        $queued = $jobs->where('status', 'queued')->values();
        $finished = $jobs->whereIn('status', ['completed', 'failed'])->values();

        $selected = $processing->take($limit);
        $remaining = max(0, $limit - $selected->count());

        if ($remaining > 0) {
            $reserveForQueued = $queued->isNotEmpty() ? min(2, $queued->count(), $remaining) : 0;
            $finishedTake = min($finished->count(), max(0, $remaining - $reserveForQueued));
            $selected = $selected->concat($finished->take($finishedTake));
            $remaining = max(0, $limit - $selected->count());
        }

        $queuedShown = 0;
        if ($remaining > 0 && $queued->isNotEmpty()) {
            $queuedSlice = $queued->take($remaining);
            $queuedShown = $queuedSlice->count();
            $selected = $selected->concat($queuedSlice);
            $remaining = max(0, $limit - $selected->count());
        }

        if ($remaining > 0 && $finished->count() > 0) {
            $alreadyIds = $selected->pluck('id')->all();
            $extraFinished = $finished->reject(fn (LabelOcrJob $j) => in_array($j->id, $alreadyIds, true))->take($remaining);
            $selected = $selected->concat($extraFinished);
        }

        $hiddenQueuedCount = max(0, $queued->count() - $queuedShown);

        return [$selected->values(), $hiddenQueuedCount];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFormSummary(LabelOcrForm $form, ?string $error = null): array
    {
        $statusKey = (string) $form->status;
        $translated = __('ocr.form_statuses.' . $statusKey, [], 'vi');
        $statusLabel = $translated === 'ocr.form_statuses.' . $statusKey ? $statusKey : $translated;
        $displayCode = $form->code ?: ('#OCR-' . $form->id);
        $sourceName = is_array($form->meta) ? ($form->meta['source_filename'] ?? null) : null;

        return [
            'id' => $form->id,
            'code' => $displayCode,
            'template_id' => strtoupper((string) $form->template_id),
            'label' => $form->code ?: ($sourceName ?: $displayCode),
            'url' => route('labeler.ocr.forms.show', $form->id),
            'status' => $statusKey,
            'status_label' => $statusLabel,
            'pages_count' => (int) ($form->pages_count ?? 0),
            'fields_count' => (int) ($form->fields_count ?? 0),
            'approved_fields_count' => (int) ($form->approved_fields_count ?? 0),
            'reviewed_fields_count' => (int) ($form->reviewed_fields_count ?? 0),
            'low_conf_fields_count' => (int) ($form->low_conf_fields_count ?? 0),
            'red_marks_count' => (int) ($form->red_marks_count ?? 0),
            'error' => $error,
        ];
    }

    private function isJobVisibleToUser(LabelOcrJob $job, ?\App\Models\User $user): bool
    {
        if ($this->permissions->canViewPii($user)) {
            return true;
        }

        foreach ($this->resolveJobForms($job) as $relatedForm) {
            if (! $this->permissions->canAccessForm($user, $relatedForm)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tìm các phiếu liên quan tới 1 tác vụ OCR (scope page → trang, field/form → trường).
     *
     * @return Collection<int, LabelOcrForm>
     */
    private function resolveJobForms(LabelOcrJob $job): Collection
    {
        $targets = array_values(array_filter(
            array_map('intval', is_array($job->target_ids) ? $job->target_ids : []),
            static fn (int $id) => $id > 0
        ));
        if (empty($targets)) {
            return collect();
        }

        $formIds = $job->scope === 'page'
            ? LabelOcrPage::query()->whereIn('id', $targets)->pluck('form_id')
            : LabelOcrField::query()->whereIn('id', $targets)->pluck('form_id');

        return LabelOcrForm::query()->whereIn('id', $formIds->unique()->all())->get(['id', 'template_id']);
    }

    private function deleteFormWithFiles(LabelOcrForm $form): void
    {
        $pages = $form->pages()->get(['id', 'original_path', 'aligned_path', 'meta']);
        $pageIds = $pages->pluck('id')->map(fn ($id) => (int) $id)->all();
        $fieldIds = $form->fields()->pluck('id')->map(fn ($id) => (int) $id)->all();

        $originalPaths = $pages->pluck('original_path')->filter()->unique()->values()->all();
        $alignedPaths = $pages->pluck('aligned_path')->filter()->unique()->values()->all();
        $originalPngPaths = $pages
            ->map(fn (LabelOcrPage $p) => is_array($p->meta) ? ($p->meta['original_png_path'] ?? null) : null)
            ->filter(fn ($v) => is_string($v) && $v !== '')
            ->unique()
            ->values()
            ->all();

        // Xoá các tác vụ hàng đợi gắn riêng với trang/trường của phiếu này
        if (! empty($pageIds) || ! empty($fieldIds)) {
            $candidateJobs = LabelOcrJob::query()
                ->whereIn('scope', ['page', 'field', 'form'])
                ->latest()
                ->take(200)
                ->get();

            foreach ($candidateJobs as $job) {
                $targets = array_map('intval', is_array($job->target_ids) ? $job->target_ids : []);
                if (empty($targets)) {
                    continue;
                }
                if ($job->scope === 'page' && empty(array_diff($targets, $pageIds))) {
                    $job->delete();
                } elseif (in_array($job->scope, ['field', 'form'], true) && ! empty($fieldIds) && empty(array_diff($targets, $fieldIds))) {
                    $job->delete();
                }
            }
        }

        $form->delete();

        $disk = Storage::disk('ocr');
        foreach (array_unique(array_merge($alignedPaths, $originalPngPaths)) as $path) {
            if (is_string($path) && $path !== '' && $disk->exists($path)) {
                $disk->delete($path);
            }
        }

        foreach ($originalPaths as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }
            $stillReferenced = LabelOcrPage::query()->where('original_path', $path)->exists();
            if (! $stillReferenced && $disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }
}
