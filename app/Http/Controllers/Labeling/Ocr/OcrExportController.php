<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrExportService;
use App\Services\Ocr\OcrServiceException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OcrExportController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrFormStatusService $statusService
    ) {}

    public function index()
    {
        $canViewPii = $this->permissions->canViewPii(Auth::user());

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
        $resolveTemplate = static fn (LabelOcrForm $form): ?LabelOcrTemplate => $templatesByVersion->get($form->template_id . ':' . $form->template_version)
            ?? $latestTemplates->get($form->template_id);

        $templates = $latestTemplates->values();

        if (! $canViewPii) {
            $templates = $templates
                ->reject(fn (LabelOcrTemplate $tpl) => $this->permissions->isRosterTemplate($tpl->template_id, $tpl->kind))
                ->values();
        }

        $visibleFormsQuery = $this->permissions->scopeVisibleForms(LabelOcrForm::query(), Auth::user());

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

        // Bản xem trước không được lộ giá trị trường PII cho người thiếu quyền
        if (! $canViewPii) {
            foreach ($previewForms as $pf) {
                $tpl = $resolveTemplate($pf);
                foreach ($pf->fields as $f) {
                    if ($this->statusService->isFieldPii($tpl, (string) $f->field_key, (string) $pf->template_id)) {
                        $f->value = '[Đã ẩn dữ liệu cá nhân]';
                        $f->ocr_text = null;
                    }
                }
            }
        }

        $knowledgeBases = LabelKnowledgeBase::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        $formChoices = (clone $visibleFormsQuery)->whereIn('status', ['approved','needs_review'])
            ->whereDoesntHave('fields', fn ($q) => $q->where('status', '!=', 'approved'))->orderBy('id')->get(['id','code','batch_id']);
        $batches = \App\Models\Labeling\Ocr\LabelOcrBatch::whereIn('id', $formChoices->pluck('batch_id')->filter())->get(['id','name']);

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
            'templates', 'formChoices', 'batches', 'blockedForms', 'blockedFormsTotal',
            'approvedCounts',
            'totalFormsCount',
            'eligibleFormsCount',
            'previewForms',
            'knowledgeBases',
            'canViewPii'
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
            'without_red' => 'boolean', 'with_marks' => 'boolean',
        ]);
        $formats = $data['formats'];
        $ids = $data['form_ids'] ?? [];
        abort_if($data['scope'] === 'single' && count($ids) !== 1, 422, 'Chọn đúng một phiếu.');
        $knowledge = in_array('knowledge', $formats, true);
        abort_if($knowledge && empty($data['knowledge_base_id']), 422, 'Chọn kho tri thức đích.');
        try {
            return DB::transaction(function () use ($request, $export, $data, $formats, $ids, $knowledge) {
                $query = $this->permissions->scopeVisibleForms(LabelOcrForm::query(), $request->user())
                    ->whereIn('status', $request->boolean('without_red', true) ? ['approved'] : ['approved','needs_review'])->when($data['template_id'] ?? null, fn ($q, $tid) => $q->where('template_id', $tid));
                if ($request->boolean('without_red', true)) {
                    $query->whereDoesntHave('marks', fn ($q) => $q->where('color','red')->whereNull('resolved_at'));
                }
                $forms = ($data['scope'] === 'batch' ? $query->where('batch_id', $data['batch_id']) : $query->whereIn('id', $ids))
                    ->orderBy('id')->lockForUpdate()->get();
                abort_if($forms->isEmpty() || ($data['scope'] !== 'batch' && $forms->count() !== count($ids)), 422, 'Có phiếu chưa đủ điều kiện xuất.');
                $pii = $this->permissions->canViewPii($request->user());
                $records = $forms->map(fn ($f) => $export->capture($f, $pii && (bool) array_diff($formats, ['knowledge','knowledge_files']), $request->boolean('with_marks')));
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
            return back()->with('error', $e->getMessage());
        }
    }
}
