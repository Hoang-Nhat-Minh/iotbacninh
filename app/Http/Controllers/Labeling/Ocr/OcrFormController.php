<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Jobs\Ocr\ProcessOcrPage;
use App\Models\Labeling\Ocr\LabelOcrBatch;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrModelService;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OcrFormController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrServiceClient $client,
        private readonly OcrModelService $modelService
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

        $rawCounts = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusCounts = [
            'all' => (int) $rawCounts->sum(),
            'pending' => (int) ($rawCounts['pending'] ?? 0) + (int) ($rawCounts['processing'] ?? 0),
            'ready' => (int) ($rawCounts['ready'] ?? 0),
            'needs_review' => (int) ($rawCounts['needs_review'] ?? 0),
            'approved' => (int) ($rawCounts['approved'] ?? 0),
            'error' => (int) ($rawCounts['error'] ?? 0),
        ];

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
        if ($canViewPii) {
            $activeJobsCount = LabelOcrJob::query()
                ->whereIn('status', ['queued', 'processing'])
                ->count();
            $recentJobs = LabelOcrJob::query()
                ->latest()
                ->take(6)
                ->get();
        } else {
            $activeJobsCount = LabelOcrJob::query()
                ->whereIn('status', ['queued', 'processing'])
                ->get(['id', 'scope', 'target_ids'])
                ->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))
                ->count();
            $recentJobs = LabelOcrJob::query()
                ->latest()
                ->take(24)
                ->get()
                ->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))
                ->take(6)
                ->values();
        }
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
                ->latest()
                ->take(40)
                ->get();

            foreach ($latestPageJobs as $pj) {
                foreach ((array) ($pj->target_ids ?? []) as $pid) {
                    $fid = $visiblePageMap->get((int) $pid);
                    if ($fid === null) {
                        continue;
                    }
                    if (! isset($formJobProgress[$fid])) {
                        $formJobProgress[$fid] = [
                            'job_id' => $pj->id,
                            'status' => $pj->status,
                            'progress' => (int) $pj->progress,
                            'stage' => $pj->status === 'queued' ? 'Đang chờ hàng đợi...' : 'Đang xử lý OCR...',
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

        $activeJobIds = collect($recentJobs)
            ->merge($latestPageJobs)
            ->filter(fn (LabelOcrJob $j) => in_array($j->status, ['queued', 'processing'], true))
            ->pluck('id')
            ->unique()
            ->values()
            ->all();

        $liveProgressMap = ! empty($activeJobIds)
            ? $this->client->getJobsProgress($activeJobIds)
            : [];

        $jobLiveMeta = [];
        foreach ($recentJobs as $rj) {
            $live = $liveProgressMap[(string) $rj->id] ?? null;
            if (is_array($live)) {
                $jobLiveMeta[$rj->id] = [
                    'progress' => max((int) $rj->progress, (int) ($live['progress'] ?? 0)),
                    'stage' => (string) ($live['stage'] ?? ($rj->status === 'queued' ? 'Đang chờ hàng đợi...' : 'Đang xử lý OCR...')),
                    'pages_done' => (int) ($live['pages_done'] ?? 0),
                    'total_pages' => (int) ($live['total_pages'] ?? 0),
                ];
            }
        }

        foreach ($formJobProgress as $fid => $info) {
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
            'files.*' => 'file|mimes:png,jpg,jpeg,webp,pdf|max:20480',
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

        $modelId = isset($validated['model_id']) ? (int) $validated['model_id'] : null;
        if ($modelId !== null) {
            $chosenModel = LabelOcrModel::find($modelId);
            if ($chosenModel === null || ! $chosenModel->enabled) {
                abort(422, 'Mô hình OCR được chọn hiện đang tắt.');
            }
            if (in_array($chosenModel->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($chosenModel)) {
                abort(422, 'Mô hình Online được chọn chưa có API key.');
            }
        } else {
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

        foreach ($request->file('files') as $index => $uploadedFile) {
            // Không tin phần mở rộng do client gửi (vd. "x.php" chứa nội dung PNG vẫn qua rule mimes)
            $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'pdf'];
            $ext = strtolower((string) ($uploadedFile->guessExtension() ?: ''));
            if (! in_array($ext, $allowedExt, true)) {
                $clientExt = strtolower((string) $uploadedFile->getClientOriginalExtension());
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

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Đã tiếp nhận ' . count($createdForms) . ' tệp vào hàng đợi xử lý OCR.',
                'batch_id' => $batch->id,
                'forms' => $createdForms,
                'job_ids' => $createdJobs,
            ], 201);
        }

        return redirect()
            ->route('labeler.ocr.index')
            ->with('success', 'Đã tiếp nhận ' . count($createdForms) . ' tệp vào hàng đợi OCR.');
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

    public function progress(): JsonResponse
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);

        if ($canViewPii) {
            $jobs = LabelOcrJob::query()
                ->latest()
                ->take(10)
                ->get(['id', 'scope', 'target_ids', 'status', 'progress', 'error', 'updated_at']);
        } else {
            $jobs = LabelOcrJob::query()
                ->latest()
                ->take(30)
                ->get(['id', 'scope', 'target_ids', 'status', 'progress', 'error', 'updated_at'])
                ->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))
                ->take(10)
                ->values();
        }

        $pageIds = $jobs
            ->where('scope', 'page')
            ->flatMap(fn (LabelOcrJob $j) => is_array($j->target_ids) ? $j->target_ids : [])
            ->filter(fn ($id) => is_numeric($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $pagesById = $pageIds->isNotEmpty()
            ? LabelOcrPage::query()->with('form:id,code,template_id,meta')->whereIn('id', $pageIds)->get()->keyBy('id')
            : collect();

        $activeIds = $jobs
            ->filter(fn (LabelOcrJob $j) => in_array($j->status, ['queued', 'processing'], true))
            ->pluck('id')
            ->all();
        $liveMap = ! empty($activeIds) ? $this->client->getJobsProgress($activeIds) : [];

        $serializedJobs = $jobs->map(function (LabelOcrJob $j) use ($pagesById, $canViewPii, $liveMap): array {
            $formLink = null;
            $restricted = false;
            if ($j->scope === 'page' && is_array($j->target_ids)) {
                foreach ($j->target_ids as $pid) {
                    $pg = $pagesById->get((int) $pid);
                    if ($pg?->form !== null) {
                        if (! $this->permissions->isRosterTemplate($pg->form->template_id) || $canViewPii) {
                            $formLink = [
                                'id' => $pg->form->id,
                                'label' => $pg->form->code ?: ($pg->form->meta['source_filename'] ?? ('#OCR-' . $pg->form->id)),
                                'url' => route('labeler.ocr.forms.show', $pg->form->id),
                            ];
                        } else {
                            $restricted = true;
                        }
                        break;
                    }
                }
            }

            $isActive = in_array($j->status, ['queued', 'processing'], true);
            $live = $isActive ? ($liveMap[(string) $j->id] ?? null) : null;
            $progress = is_array($live)
                ? max((int) $j->progress, (int) ($live['progress'] ?? 0))
                : (int) $j->progress;
            $stage = is_array($live) && ! empty($live['stage'])
                ? (string) $live['stage']
                : ($j->status === 'queued' ? 'Đang chờ hàng đợi...' : ($j->status === 'processing' ? 'Đang xử lý OCR...' : null));

            return [
                'id' => $j->id,
                'scope' => $j->scope,
                'status' => $j->status,
                'progress' => $progress,
                'stage' => $stage,
                'pages_done' => is_array($live) ? (int) ($live['pages_done'] ?? 0) : 0,
                'total_pages' => is_array($live) ? (int) ($live['total_pages'] ?? 0) : 0,
                'error' => $restricted ? null : $j->error,
                'form' => $formLink,
                'delete_url' => $restricted ? null : route('labeler.ocr.jobs.destroy', $j->id),
                'updated_at' => $j->updated_at?->toIso8601String(),
            ];
        })->values();

        $activeCount = $canViewPii
            ? LabelOcrJob::query()
                ->whereIn('status', ['queued', 'processing'])
                ->count()
            : LabelOcrJob::query()
                ->whereIn('status', ['queued', 'processing'])
                ->get(['id', 'scope', 'target_ids'])
                ->filter(fn (LabelOcrJob $j) => $this->isJobVisibleToUser($j, $user))
                ->count();

        return response()->json([
            'success' => true,
            'active_count' => $activeCount,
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
