<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use Illuminate\Support\Facades\Auth;

class OcrExportController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrFormStatusService $statusService
    ) {}

    public function index()
    {
        $canViewPii = $this->permissions->canViewPii(Auth::user());

        $templates = LabelOcrTemplate::query()
            ->orderBy('template_id')
            ->orderByDesc('synced_at')
            ->orderByDesc('id')
            ->get()
            ->unique('template_id')
            ->values();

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
            ->with(['fields' => fn ($q) => $q->take(3)])
            ->latest()
            ->take(3)
            ->get();

        // Bản xem trước không được lộ giá trị trường PII cho người thiếu quyền
        if (! $canViewPii) {
            foreach ($previewForms as $pf) {
                $tpl = $this->statusService->getTemplateForForm($pf);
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

        return view('labeling.ocr.export', compact(
            'templates',
            'approvedCounts',
            'totalFormsCount',
            'eligibleFormsCount',
            'previewForms',
            'knowledgeBases',
            'canViewPii'
        ));
    }
}
