<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrUsage;
use App\Services\Ocr\OcrServiceClient;

class OcrModelController extends Controller
{
    public function __construct(
        private readonly OcrServiceClient $client
    ) {}

    public function index()
    {
        $models = LabelOcrModel::query()
            ->with('fallbackModel')
            ->orderBy('kind')
            ->orderBy('name')
            ->get();

        $todayUsage = LabelOcrUsage::query()
            ->whereDate('day', today())
            ->get()
            ->keyBy('model_id');

        $allowOnline = (bool) config('services.ocr.allow_online_models', false);
        $serviceHealthy = $this->client->isHealthy();

        return view('labeling.ocr.models', compact('models', 'todayUsage', 'allowOnline', 'serviceHealthy'));
    }
}
