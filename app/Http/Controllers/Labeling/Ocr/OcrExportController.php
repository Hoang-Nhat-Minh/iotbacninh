<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrExportService;
use App\Services\Ocr\OcrServiceException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OcrExportController extends Controller
{
    public function __construct(
        private readonly OcrFormStatusService $statusService
    ) {}

    public function index()
    {
        $allTemplates = LabelOcrTemplate::query()
            ->orderBy('template_id')
            ->orderByDesc('id')
            ->get();

        $templatesByVersion = $allTemplates
            ->unique(fn (LabelOcrTemplate $tpl) => $tpl->template_id . ':' . $tpl->version)
            ->keyBy(fn (LabelOcrTemplate $tpl) => $tpl->template_id . ':' . $tpl->version);
        $latestTemplates = $allTemplates
            ->unique('template_id')
            ->keyBy('template_id');
        $resolveTemplate = fn (LabelOcrForm $form): ?LabelOcrTemplate => $templatesByVersion->get($form->template_id . ':' . $form->template_version)
            ?? $latestTemplates->get($form->template_id)
            ?? $this->statusService->hydrateDynamicTemplate($form);

        $templates = $latestTemplates->values();

        $visibleFormsQuery = LabelOcrForm::query();

        $totalFormsCount = (clone $visibleFormsQuery)->count();
        $eligibleFormsCount = (clone $visibleFormsQuery)
            ->where('status', 'approved')
            ->whereDoesntHave('marks', fn ($q) => $q->where('color', 'red')->whereNull('resolved_at'))
            ->count();

        $approvedCounts = (clone $visibleFormsQuery)
            ->where('status', 'approved')
            ->selectRaw('template_id, COUNT(*) as total')
            ->groupBy('template_id')
            ->pluck('total', 'template_id');

        $previewForms = (clone $visibleFormsQuery)
            ->where('status', 'approved')
            ->with('fields')
            ->latest()
            ->take(3)
            ->get();

        $knowledgeBases = LabelKnowledgeBase::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $formChoices = (clone $visibleFormsQuery)->whereIn('status', ['approved', 'needs_review'])
            ->whereDoesntHave('fields', fn ($q) => $q->where('status', '!=', 'approved'))
            ->withCount(['marks as open_red_marks' => fn ($m) => $m->where('color', 'red')->whereNull('resolved_at')])
            ->orderBy('id')
            ->get(['id', 'code', 'batch_id', 'status']);
        $batches = \App\Models\Labeling\Ocr\LabelOcrBatch::whereIn('id', $formChoices->pluck('batch_id')->filter())
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(function ($batch) use ($formChoices) {
                $inBatch = $formChoices->where('batch_id', $batch->id);
                $batch->eligible_without_red = $inBatch
                    ->filter(fn ($f) => $f->status === 'approved' && (int) $f->open_red_marks === 0)
                    ->count();
                $batch->total_exportable = $inBatch->count();

                return $batch;
            });

        // A Word draft takes any form whose OCR has finished, approved or not.
        $draftChoices = $this->draftableForms()
            ->withCount([
                'fields as pending_fields' => fn ($q) => $q->where('status', '!=', 'approved'),
                'marks as open_red_marks' => fn ($m) => $m->where('color', 'red')->whereNull('resolved_at'),
            ])
            ->orderBy('id')
            ->get(['id', 'code', 'batch_id', 'status']);
        $draftBatches = \App\Models\Labeling\Ocr\LabelOcrBatch::whereIn('id', $draftChoices->pluck('batch_id')->filter())
            ->orderBy('id')
            ->get(['id', 'name'])
            ->each(fn ($batch) => $batch->draft_count = $draftChoices->where('batch_id', $batch->id)->count());

        // Say why the other forms cannot be exported by default: one field edited after review
        // is enough to drop a form from the list, which otherwise looks like an empty, broken selector.
        $choiceIds = $formChoices->pluck('id');
        $blockedQuery = (clone $visibleFormsQuery)
            ->when($choiceIds->isNotEmpty(), fn ($query) => $query->where(fn ($q) => $q
                ->whereNotIn('id', $choiceIds)
                ->orWhereHas('marks', fn ($m) => $m->where('color', 'red')->whereNull('resolved_at'))
            ));

        $blockedFormsTotal = (clone $blockedQuery)->count();
        $blockedForms = $blockedQuery
            ->withCount(['marks as open_red_marks' => fn ($m) => $m->where('color', 'red')->whereNull('resolved_at')])
            ->with(['fields' => fn ($q) => $q->where('status', '!=', 'approved')->orderBy('page_no')->orderBy('id')])
            ->orderBy('id')
            ->take(20)
            ->get()
            ->map(function (LabelOcrForm $form) use ($resolveTemplate, $choiceIds) {
                $tpl = $resolveTemplate($form);
                return [
                    'form' => $form,
                    'in_choices' => $choiceIds->contains($form->id),
                    'pending_count' => $form->fields->count(),
                    'pending' => $form->fields->take(3)->map(function ($f) use ($tpl) {
                        $def = $this->statusService->resolveFieldView($tpl, $f->field_key);
                        $label = \Illuminate\Support\Str::limit((string) ($def['label'] ?? $f->field_key), 60);
                        return trim(($def['question'] ?? '') . ' · ' . $label, ' ·') . ' (trang ' . $f->page_no . ')';
                    })->all(),
                    'red' => (int) $form->open_red_marks,
                ];
            });

        return view('labeling.ocr.export', compact(
            'templates', 'formChoices', 'batches', 'draftChoices', 'draftBatches', 'blockedForms', 'blockedFormsTotal',
            'approvedCounts',
            'totalFormsCount',
            'eligibleFormsCount',
            'previewForms',
            'knowledgeBases'
        ));
    }

    public function generate(Request $request, OcrExportService $export)
    {
        $data = $request->validate([
            'scope' => 'required|in:single,selected,batch',
            'form_ids' => 'required_unless:scope,batch|array',
            'form_ids.*' => 'required|integer|distinct',
            'batch_id' => 'required_if:scope,batch|nullable|integer',
            'formats' => 'required|array|min:1', 'formats.*' => 'in:docx,xlsx,json,md,training,knowledge,knowledge_files|distinct',
            'template_id' => 'nullable|string|max:64', 'knowledge_base_id' => 'nullable|integer',
            'without_red' => 'boolean', 'with_marks' => 'boolean', 'draft' => 'boolean',
        ]);
        $formats = $data['formats'];
        $ids = $data['form_ids'] ?? [];
        if ($data['scope'] === 'single' && count($ids) !== 1) {
            return $this->rejectExport($request, 'Vui lòng chọn đúng một phiếu.');
        }
        $draft = $request->boolean('draft');
        if ($draft && $formats !== ['docx']) {
            return $this->rejectExport($request, 'Bản nháp chưa duyệt chỉ được xuất Word, không xuất định dạng khác và không đẩy vào Kho tri thức.');
        }
        $knowledge = in_array('knowledge', $formats, true);
        if ($knowledge && empty($data['knowledge_base_id'])) {
            return $this->rejectExport($request, 'Vui lòng chọn Kho tri thức RAG đích trước khi đẩy tri thức.');
        }
        try {
            if ($draft) {
                return $this->generateDraft($request, $export, $data);
            }

            return DB::transaction(function () use ($request, $export, $data, $formats, $ids, $knowledge) {
                $withoutRed = $request->boolean('without_red', true);
                $baseQuery = LabelOcrForm::query()
                    ->when($data['template_id'] ?? null, fn ($q, $tid) => $q->where('template_id', $tid));
                $query = (clone $baseQuery)
                    ->whereIn('status', $withoutRed ? ['approved'] : ['approved', 'needs_review']);
                if ($withoutRed) {
                    $query->whereDoesntHave('marks', fn ($q) => $q->where('color', 'red')->whereNull('resolved_at'));
                }
                $forms = ($data['scope'] === 'batch' ? $query->where('batch_id', $data['batch_id']) : $query->whereIn('id', $ids))
                    ->orderBy('id')->lockForUpdate()->get();
                if ($forms->isEmpty() || ($data['scope'] !== 'batch' && $forms->count() !== count($ids))) {
                    $message = 'Có phiếu chưa đủ điều kiện xuất.';
                    if ($withoutRed) {
                        $redCheckQuery = (clone $baseQuery)
                            ->whereIn('status', ['approved', 'needs_review'])
                            ->whereDoesntHave('fields', fn ($q) => $q->where('status', '!=', 'approved'))
                            ->whereHas('marks', fn ($q) => $q->where('color', 'red')->whereNull('resolved_at'));
                        $hasBlockedRed = ($data['scope'] === 'batch'
                            ? $redCheckQuery->where('batch_id', $data['batch_id'])
                            : $redCheckQuery->whereIn('id', $ids))->exists();
                        if ($hasBlockedRed) {
                            $message = 'Phiếu đang chọn còn dấu đỏ chưa xử lý. Hãy đóng dấu đỏ trong phiếu hoặc bỏ chọn “Chỉ lấy phiếu không còn dấu đỏ” để xuất.';
                        }
                    }

                    return $this->rejectExport($request, $message);
                }
                $includePii = (bool) array_diff($formats, ['knowledge', 'knowledge_files']);
                $records = $forms->map(fn ($f) => $export->capture($f, $includePii, $request->boolean('with_marks')));
                $files = $export->files($records, $formats);
                if ($knowledge) {
                    $export->publish($records, $data['knowledge_base_id']);
                }
                foreach ($forms as $i => $form) {
                    $form->snapshots()->create(['version' => $records[$i]['version'], 'data' => $records[$i],
                        'created_by' => $request->user()->id]);
                }
                return $files ? $export->download($files) : back()->with('success', 'Đã cập nhật tài liệu và các đoạn tri thức.');
            });
        } catch (OcrServiceException $e) {
            return $this->rejectExport($request, $e->getMessage());
        } catch (HttpException $e) {
            if (! $request->expectsJson() && $e->getStatusCode() === 422) {
                return back()->withInput()->with('error', $e->getMessage() ?: 'Có phiếu chưa đủ điều kiện xuất.');
            }
            throw $e;
        }
    }

    /** Bản nháp Word chỉ đọc dữ liệu: không tạo bản chụp, không đổi trạng thái duyệt, không nạp Kho tri thức. */
    private function generateDraft(Request $request, OcrExportService $export, array $data)
    {
        $ids = $data['form_ids'] ?? [];
        $query = $this->draftableForms()->when($data['template_id'] ?? null, fn ($q, $tid) => $q->where('template_id', $tid));
        $forms = ($data['scope'] === 'batch' ? $query->where('batch_id', $data['batch_id']) : $query->whereIn('id', $ids))
            ->orderBy('id')->get();
        if ($forms->isEmpty() || ($data['scope'] !== 'batch' && $forms->count() !== count($ids))) {
            return $this->rejectExport($request, 'Có phiếu chưa OCR xong hoặc không thuộc mẫu đang lọc nên chưa xuất được bản nháp.');
        }

        return $export->download($export->files($forms->map(fn ($f) => $export->capture($f, true, false, true)), ['docx']));
    }

    private function draftableForms(): Builder
    {
        return LabelOcrForm::query()->whereIn('status', ['ready', 'needs_review', 'approved'])->whereHas('fields');
    }

    private function rejectExport(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            abort(422, $message);
        }

        return back()->withInput()->with('error', $message);
    }
}
