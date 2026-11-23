<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use App\Services\Ocr\OcrTemplateSyncService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class OcrTemplateController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrServiceClient $client,
        private readonly OcrTemplateSyncService $syncService
    ) {}

    public function index()
    {
        $templates = LabelOcrTemplate::query()
            ->orderBy('template_id')
            ->orderByDesc('id')
            ->get();

        $canSync = $this->permissions->canSyncTemplates(Auth::user());
        $serviceHealthy = $this->client->isHealthy();

        return view('labeling.ocr.templates', compact('templates', 'canSync', 'serviceHealthy'));
    }

    public function sync(): RedirectResponse
    {
        try {
            $stats = $this->syncService->sync();

            return redirect()
                ->route('labeler.ocr.templates.index')
                ->with('success', "Đã đồng bộ {$stats['total']} mẫu phiếu (thêm mới: {$stats['created']}, cập nhật: {$stats['updated']}).");
        } catch (OcrServiceException $e) {
            return redirect()
                ->route('labeler.ocr.templates.index')
                ->with('error', $e->getMessage());
        }
    }
}
