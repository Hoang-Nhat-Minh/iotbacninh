<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrModelDefault;
use App\Models\Labeling\Ocr\LabelOcrUsage;
use App\Services\Ocr\OcrModelService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class OcrModelController extends Controller
{
    public function __construct(
        private readonly OcrServiceClient $client,
        private readonly OcrModelService $modelService
    ) {}

    public function index(Request $request)
    {
        $kind = (string) $request->query('kind', '');
        $allModelsList = LabelOcrModel::query()
            ->orderBy('kind')
            ->orderBy('name')
            ->get();

        $kindCounts = [
            'all' => $allModelsList->count(),
            'local' => $allModelsList->where('kind', 'local')->count(),
            'online' => $allModelsList->where('kind', 'online')->count(),
        ];

        $models = LabelOcrModel::query()
            ->with('fallbackModel')
            ->when(in_array($kind, ['local', 'online'], true), fn ($q) => $q->where('kind', $kind))
            ->orderByRaw("CASE WHEN kind = 'online' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $localModels = $allModelsList->where('kind', 'local')->values();
        $todayUsage = LabelOcrUsage::query()
            ->whereDate('day', today())
            ->get()
            ->keyBy('model_id');

        $allowOnline = $this->modelService->isOnlineAllowed();
        $serviceHealth = $this->client->diagnoseHealth();
        $serviceHealthy = (bool) ($serviceHealth['ok'] ?? false);

        return view('labeling.ocr.models', compact(
            'models',
            'localModels',
            'todayUsage',
            'allowOnline',
            'serviceHealth',
            'serviceHealthy',
            'kind',
            'kindCounts'
        ));
    }

    public function store(Request $request)
    {
        $validated = $this->validateModel($request);
        $config = $this->buildConfig($validated);

        $fallbackId = isset($validated['fallback_model_id']) ? (int) $validated['fallback_model_id'] : null;
        $model = new LabelOcrModel([
            'name' => trim($validated['name']),
            'kind' => $validated['kind'],
            'provider' => $validated['provider'],
            'config' => $config,
            'secret' => filled($validated['secret'] ?? null) ? trim((string) $validated['secret']) : null,
            'enabled' => $request->boolean('enabled'),
            'fallback_model_id' => $fallbackId,
            'rate_limit_per_min' => $validated['rate_limit_per_min'] ?? null,
            'created_by' => Auth::id(),
        ]);

        $connectWarning = null;
        if ($model->kind === 'local' && $model->enabled) {
            $connectError = $this->probeModelConnectivity($model);
            if ($connectError !== null) {
                $msg = "Không thể bật \"{$model->name}\": {$connectError}";
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => $msg], 422);
                }
                $model->enabled = false;
                $connectWarning = "Đã thêm cấu hình \"{$model->name}\", nhưng chưa thể bật vì lỗi kết nối: {$connectError}";
            }
        }

        $model->save();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'model' => $this->serializeModel($model),
            ], 201);
        }

        if ($connectWarning !== null) {
            return redirect()
                ->route('labeler.ocr.models.index')
                ->with('error', $connectWarning);
        }

        return redirect()
            ->route('labeler.ocr.models.index')
            ->with('success', "Đã thêm mô hình OCR \"{$model->name}\".");
    }

    public function update(Request $request, LabelOcrModel $model)
    {
        if ($request->boolean('toggle_enabled')) {
            $willEnable = ! $model->enabled;
            if ($willEnable) {
                $connectError = $this->probeModelConnectivity($model);
                if ($connectError !== null) {
                    $msg = "Không thể bật \"{$model->name}\": {$connectError}";

                    return $request->expectsJson()
                        ? response()->json(['success' => false, 'message' => $msg], 422)
                        : redirect()->route('labeler.ocr.models.index')->with('error', $msg);
                }
            }

            $model->enabled = $willEnable;
            $model->save();

            if ($request->expectsJson()) {
                return response()->json(['success' => true, 'model' => $this->serializeModel($model)]);
            }

            $msg = $willEnable
                ? "Đã kết nối thành công và bật mô hình \"{$model->name}\"."
                : "Mô hình \"{$model->name}\" đã tắt.";
            if ($willEnable && $model->kind === 'online' && ! $this->modelService->isOnlineAllowed()) {
                $msg .= ' Lưu ý: công tắc "Cho phép Online" ở góc trên đang tắt.';
            }

            return redirect()
                ->route('labeler.ocr.models.index')
                ->with('success', $msg);
        }

        $validated = $this->validateModel($request);
        $config = $this->buildConfig($validated);

        $fallbackId = isset($validated['fallback_model_id']) ? (int) $validated['fallback_model_id'] : null;
        if ($fallbackId === $model->id) {
            $fallbackId = null;
        }

        $secretProvided = filled($validated['secret'] ?? null) || $request->boolean('clear_secret');
        if (! $secretProvided && ! empty($model->secret)) {
            $oldHost = $this->modelService->endpointHost($this->modelService->effectiveEndpoint((string) $model->provider, $model->config ?? []));
            $newHost = $this->modelService->endpointHost($this->modelService->effectiveEndpoint((string) $validated['provider'], $config));
            if ($oldHost !== $newHost) {
                $msg = 'Endpoint đã đổi sang máy chủ khác — vui lòng nhập lại API key để tránh gửi key cũ ra máy chủ mới.';

                return $request->expectsJson()
                    ? response()->json(['success' => false, 'message' => $msg], 422)
                    : redirect()->back()->withInput()->with('error', $msg);
            }
        }

        $model->name = trim($validated['name']);
        $model->kind = $validated['kind'];
        $model->provider = $validated['provider'];
        $model->config = $config;
        $model->enabled = $request->boolean('enabled');
        $model->fallback_model_id = $fallbackId;
        $model->rate_limit_per_min = $validated['rate_limit_per_min'] ?? null;

        if ($request->boolean('clear_secret')) {
            $model->secret = null;
        } elseif (filled($validated['secret'] ?? null)) {
            $model->secret = trim((string) $validated['secret']);
        }

        $connectWarning = null;
        if ($model->kind === 'local' && $model->enabled) {
            $connectError = $this->probeModelConnectivity($model);
            if ($connectError !== null) {
                $msg = "Không thể bật \"{$model->name}\": {$connectError}";
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => $msg], 422);
                }
                $model->enabled = false;
                $connectWarning = "Đã lưu cấu hình \"{$model->name}\", nhưng chưa thể bật vì lỗi kết nối: {$connectError}";
            }
        }

        $model->save();

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'model' => $this->serializeModel($model),
            ]);
        }

        if ($connectWarning !== null) {
            return redirect()
                ->route('labeler.ocr.models.index')
                ->with('error', $connectWarning);
        }

        return redirect()
            ->route('labeler.ocr.models.index')
            ->with('success', "Đã cập nhật cấu hình mô hình \"{$model->name}\".");
    }

    public function destroy(Request $request, LabelOcrModel $model)
    {
        $name = $model->name;
        $model->delete();

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()
            ->route('labeler.ocr.models.index')
            ->with('success', "Đã xóa mô hình \"{$name}\".");
    }

    public function toggleOnline(Request $request)
    {
        $allow = $request->has('allow')
            ? $request->boolean('allow')
            : ! $this->modelService->isOnlineAllowed();

        $this->modelService->setOnlineAllowed($allow);

        $msg = $allow
            ? 'Đã bật cho phép sử dụng mô hình Online.'
            : 'Đã tắt toàn bộ mô hình Online; hệ thống chỉ dùng mô hình Local.';

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'allow_online_models' => $allow, 'message' => $msg]);
        }

        return redirect()->route('labeler.ocr.models.index')->with('success', $msg);
    }

    public function saveDefaults(Request $request)
    {
        $validated = $request->validate([
            'defaults' => 'nullable|array',
            'defaults.*' => 'array',
            'defaults.*.*' => 'nullable|integer|exists:label_ocr_models,id',
        ]);

        $allowedTypes = ['text_line', 'text_block', 'number'];
        foreach (($validated['defaults'] ?? []) as $templateId => $typeMap) {
            if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/i', (string) $templateId)) {
                continue;
            }
            foreach ($typeMap as $fieldType => $modelId) {
                if (! in_array($fieldType, $allowedTypes, true)) {
                    continue;
                }
                if ($modelId === null || $modelId === '') {
                    LabelOcrModelDefault::query()
                        ->where('template_id', (string) $templateId)
                        ->where('field_type', $fieldType)
                        ->delete();
                } else {
                    LabelOcrModelDefault::updateOrCreate(
                        ['template_id' => (string) $templateId, 'field_type' => $fieldType],
                        ['model_id' => (int) $modelId]
                    );
                }
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }

        return redirect()
            ->route('labeler.ocr.models.index')
            ->with('success', 'Đã lưu cấu hình mô hình mặc định theo mẫu phiếu.');
    }

    public function health(): JsonResponse
    {
        return response()->json($this->client->diagnoseHealth());
    }

    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'model_id' => 'nullable|integer|exists:label_ocr_models,id',
            'kind' => 'nullable|in:local,online',
            'provider' => 'nullable|in:llamaparse,openai_compatible,local_openai',
            'endpoint' => ['nullable', 'string', 'max:500', $this->endpointRule()],
            'model_name' => 'nullable|string|max:150',
            'temperature' => 'nullable|numeric|min:0|max:2',
            'system_prompt' => 'nullable|string|max:2000',
            'language' => 'nullable|string|max:20',
            'result_type' => 'nullable|in:markdown,text',
            'secret' => 'nullable|string|max:500',
            'clear_secret' => 'nullable|boolean',
        ]);

        $existing = ! empty($validated['model_id']) ? LabelOcrModel::find((int) $validated['model_id']) : null;
        if ($existing === null && empty($validated['provider'])) {
            return response()->json([
                'success' => false,
                'message' => 'Thiếu thông tin mô hình cần kiểm tra.',
            ], 422);
        }

        $provider = (string) ($validated['provider'] ?? $existing->provider);
        $kind = (string) ($validated['kind'] ?? $existing?->kind ?? ($provider === 'local_openai' ? 'local' : 'online'));
        $config = ! empty($validated['provider'])
            ? $this->buildConfig(array_merge($validated, ['provider' => $provider]))
            : ($existing?->config ?? []);

        $secret = null;
        if ($request->boolean('clear_secret')) {
            $secret = null;
        } elseif (filled($validated['secret'] ?? null)) {
            $secret = trim((string) $validated['secret']);
        } elseif ($existing !== null && ! empty($existing->secret)) {
            $oldHost = $this->modelService->endpointHost($this->modelService->effectiveEndpoint((string) $existing->provider, $existing->config ?? []));
            $newHost = $this->modelService->endpointHost($this->modelService->effectiveEndpoint($provider, $config));
            if ($oldHost !== $newHost) {
                return response()->json([
                    'success' => false,
                    'service' => null,
                    'model' => [
                        'ok' => false,
                        'latency_ms' => 0,
                        'message' => 'Endpoint khác máy chủ đã lưu — hãy nhập lại API key để kiểm tra.',
                    ],
                    'warning' => null,
                ], 422);
            }
            $secret = $existing->secret;
        } elseif ($provider === 'llamaparse' && $this->modelService->canUseEnvLlamaKey($config)) {
            $envKey = trim((string) config('services.ocr.llama_cloud_api_key', ''));
            $secret = $envKey !== '' ? $envKey : null;
        }

        // Bước 1: Kiểm tra kết nối tới dịch vụ OCR nội bộ trước
        $service = $this->client->diagnoseHealth();
        if (! ($service['ok'] ?? false)) {
            return response()->json([
                'success' => false,
                'service' => $service,
                'model' => [
                    'ok' => false,
                    'skipped' => true,
                    'message' => 'Chưa thể kiểm tra mô hình vì dịch vụ OCR nội bộ chưa kết nối.',
                ],
                'warning' => null,
            ]);
        }

        // Bước 2: Kiểm tra API key & kết nối tới provider bên ngoài (0 parse credit)
        if (in_array($provider, ['openai_compatible', 'llamaparse'], true) && empty($secret)) {
            return response()->json([
                'success' => false,
                'service' => $service,
                'model' => [
                    'ok' => false,
                    'latency_ms' => 0,
                    'message' => 'Chưa nhập API key cho mô hình này.',
                ],
                'warning' => null,
            ]);
        }

        $serviceConfig = [
            'id' => $existing?->id,
            'name' => $existing?->name ?? $provider,
            'provider' => $provider,
            'kind' => $kind,
            'config' => $config,
            'secret' => $secret,
        ];

        try {
            $verifyRes = $this->client->verifyModel($serviceConfig);
        } catch (OcrServiceException $e) {
            $verifyRes = [
                'ok' => false,
                'latency_ms' => 0,
                'message' => $e->getMessage(),
            ];
        }

        $warning = ($kind === 'online' && ! $this->modelService->isOnlineAllowed())
            ? 'API key đã được kiểm tra nhưng công tắc "Mô hình Online" ở góc trên hiện đang tắt — nhớ bật lên để sử dụng.'
            : null;

        return response()->json([
            'success' => (bool) ($verifyRes['ok'] ?? false),
            'service' => $service,
            'model' => $verifyRes,
            'warning' => $warning,
        ]);
    }

    public function test(Request $request, LabelOcrModel $model)
    {
        $request->validate([
            'file' => 'required|image|mimes:png,jpg,jpeg,webp|max:10240',
        ]);

        if ($model->kind === 'online' && ! $this->modelService->isOnlineAllowed()) {
            return response()->json([
                'success' => false,
                'message' => 'Công tắc "Cho phép dùng mô hình Online" đang tắt. Hãy bật lên ở góc trên trước khi thử nghiệm.',
            ], 422);
        }

        if (in_array($model->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($model)) {
            return response()->json([
                'success' => false,
                'message' => 'Chưa nhập API key cho mô hình này. Bấm Sửa để dán API key hoặc đặt biến môi trường LLAMA_CLOUD_API_KEY trước khi thử.',
            ], 422);
        }

        if (! $this->modelService->consumeRateLimit($model)) {
            return response()->json([
                'success' => false,
                'message' => 'Đã chạm giới hạn số lượt gọi/phút của mô hình này.',
            ], 429);
        }

        $uploaded = $request->file('file');

        try {
            $result = $this->client->testModel(
                $this->modelService->buildServiceConfig($model),
                $uploaded->getRealPath(),
                $uploaded->getClientOriginalName()
            );
            $this->modelService->recordUsage($model->id, 1, 1);

            return response()->json([
                'success' => true,
                'text' => (string) ($result['text'] ?? ''),
                'conf' => $result['conf'] ?? null,
                'words' => $result['words'] ?? [],
                'latency_ms' => $result['latency_ms'] ?? null,
            ]);
        } catch (OcrServiceException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 502);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateModel(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:150',
            'kind' => 'required|in:local,online',
            'provider' => 'required|in:llamaparse,openai_compatible,local_openai',
            'endpoint' => ['nullable', 'string', 'max:500', $this->endpointRule()],
            'model_name' => 'nullable|string|max:150',
            'temperature' => 'nullable|numeric|min:0|max:2',
            'system_prompt' => 'nullable|string|max:2000',
            'language' => 'nullable|string|max:20',
            'result_type' => 'nullable|in:markdown,text',
            'secret' => 'nullable|string|max:500',
            'clear_secret' => 'nullable|boolean',
            'enabled' => 'nullable|boolean',
            'fallback_model_id' => 'nullable|integer|exists:label_ocr_models,id',
            'rate_limit_per_min' => 'nullable|integer|min:1|max:10000',
        ]);
    }

    private function endpointRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $error = $this->modelService->validateEndpoint(is_string($value) ? $value : null);
            if ($error !== null) {
                $fail($error);
            }
        };
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildConfig(array $validated): array
    {
        $provider = (string) $validated['provider'];

        return match ($provider) {
            'openai_compatible', 'local_openai' => array_filter([
                'endpoint' => rtrim(trim((string) ($validated['endpoint'] ?? '')), '/'),
                'model' => trim((string) ($validated['model_name'] ?? '')),
                'temperature' => isset($validated['temperature']) && $validated['temperature'] !== ''
                    ? (float) $validated['temperature']
                    : 0.0,
                'system_prompt' => trim((string) ($validated['system_prompt'] ?? '')),
            ], static fn ($v) => $v !== ''),
            'llamaparse' => array_filter([
                'endpoint' => rtrim(trim((string) ($validated['endpoint'] ?? '')), '/') ?: 'https://api.cloud.llamaindex.ai',
                'tier' => trim((string) ($validated['model_name'] ?? '')) ?: 'agentic',
                'language' => trim((string) ($validated['language'] ?? '')) ?: 'vi',
                'result_type' => in_array(($validated['result_type'] ?? ''), ['markdown', 'text'], true)
                    ? (string) $validated['result_type']
                    : 'markdown',
                'system_prompt' => trim((string) ($validated['system_prompt'] ?? '')),
            ], static fn ($v) => $v !== ''),
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeModel(LabelOcrModel $model): array
    {
        return [
            'id' => $model->id,
            'name' => $model->name,
            'kind' => $model->kind,
            'provider' => $model->provider,
            'config' => $model->config,
            'masked_secret' => $model->masked_secret,
            'enabled' => $model->enabled,
            'fallback_model_id' => $model->fallback_model_id,
            'rate_limit_per_min' => $model->rate_limit_per_min,
        ];
    }

    /**
     * Kiểm tra kết nối thật tới dịch vụ OCR & endpoint/API key của mô hình trước khi cho phép bật.
     * Trả về null nếu sẵn sàng, hoặc chuỗi lỗi tiếng Việt nếu không kết nối được.
     */
    private function probeModelConnectivity(LabelOcrModel $model): ?string
    {
        if (in_array($model->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($model)) {
            return 'Chưa thiết lập API key cho mô hình này. Hãy bấm Sửa để nhập API key trước khi bật.';
        }

        $service = $this->client->diagnoseHealth();
        if (! ($service['ok'] ?? false)) {
            $reason = $service['error'] ?? ($service['base_url'] ?? 'Không thể kết nối');

            return "Dịch vụ OCR nội bộ chưa kết nối ({$reason}).";
        }

        try {
            $verifyRes = $this->client->verifyModel($this->modelService->buildServiceConfig($model));
        } catch (OcrServiceException $e) {
            return $e->getMessage();
        }

        if (! ($verifyRes['ok'] ?? false)) {
            return (string) ($verifyRes['message'] ?? 'Không kết nối được tới mô hình.');
        }

        return null;
    }
}
