<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\LabelKnowledgeBase;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrPermissionService;
use Illuminate\Support\Facades\Auth;

class OcrExportController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions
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

        $approvedCounts = LabelOcrForm::query()
            ->where('status', 'approved')
            ->selectRaw('template_id, COUNT(*) as total')
            ->groupBy('template_id')
            ->pluck('total', 'template_id');

        $knowledgeBases = LabelKnowledgeBase::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->get();

        return view('labeling.ocr.export', compact(
            'templates',
            'approvedCounts',
            'knowledgeBases',
            'canViewPii'
        ));
    }
}
