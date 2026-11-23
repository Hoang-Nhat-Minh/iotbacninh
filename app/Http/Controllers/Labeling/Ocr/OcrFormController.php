<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OcrFormController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrServiceClient $client
    ) {}

    public function index(Request $request)
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);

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

        $rosterTemplateIds = LabelOcrTemplate::query()
            ->where('kind', 'roster')
            ->pluck('template_id')
            ->all();

        $query = LabelOcrForm::query()
            ->with(['batch', 'creator'])
            ->withCount(['pages', 'fields']);

        if (! $canViewPii) {
            $query->where(function ($q) use ($rosterTemplateIds): void {
                $q->where('template_id', 'not like', 'ds%');
                if (! empty($rosterTemplateIds)) {
                    $q->whereNotIn('template_id', $rosterTemplateIds);
                }
            });
        }

        if ($request->filled('template_id')) {
            $query->where('template_id', (string) $request->input('template_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('surveyor', 'like', "%{$search}%")
                    ->orWhere('template_id', 'like', "%{$search}%");
            });
        }

        $forms = $query->latest()->paginate(20)->withQueryString();
        $serviceHealthy = $this->client->isHealthy();
        $activeJobsCount = LabelOcrJob::query()
            ->whereIn('status', ['queued', 'processing'])
            ->count();

        return view('labeling.ocr.index', compact(
            'forms',
            'templates',
            'canViewPii',
            'serviceHealthy',
            'activeJobsCount'
        ));
    }

    public function progress(): JsonResponse
    {
        $jobs = LabelOcrJob::query()
            ->whereIn('status', ['queued', 'processing'])
            ->latest()
            ->take(20)
            ->get(['id', 'scope', 'status', 'progress', 'error', 'updated_at']);

        return response()->json([
            'success' => true,
            'active_count' => $jobs->count(),
            'jobs' => $jobs,
        ]);
    }
}
