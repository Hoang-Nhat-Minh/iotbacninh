<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrModelDefault;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\Labeling\Ocr\LabelOcrUsage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;

class OcrModelService
{
    private const SETTINGS_FILE = '_settings.json';

    public function __construct(
        private readonly OcrFormStatusService $statusService,
        private readonly OcrPermissionService $permissions
    ) {}

    private function readSettings(): array
    {
        $disk = Storage::disk('ocr');
        if (! $disk->exists(self::SETTINGS_FILE)) {
            return [];
        }

        $decoded = json_decode((string) $disk->get(self::SETTINGS_FILE), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function writeSettings(array $data): void
    {
        Storage::disk('ocr')->put(
            self::SETTINGS_FILE,
            (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    public function isOnlineAllowed(): bool
    {
        $decoded = $this->readSettings();
        if (array_key_exists('allow_online_models', $decoded)) {
            return (bool) $decoded['allow_online_models'];
        }

        return (bool) config('services.ocr.allow_online_models', false);
    }

    public function setOnlineAllowed(bool $allowed): void
    {
        $current = $this->readSettings();
        $current['allow_online_models'] = $allowed;
        $this->writeSettings($current);
    }

    /**
     * Lấy cấu hình mặc định (Loại phiếu + Mô hình OCR) ưu tiên theo từng người dùng, fallback về mặc định chung.
     *
     * @return array{template_id: string, model_id: ?int, is_custom: bool}
     */
    public function getUploadDefaults(?int $userId = null): array
    {
        $settings = $this->readSettings();
        $raw = null;

        if ($userId !== null && is_array($settings['upload_defaults_by_user'][(string) $userId] ?? null)) {
            $raw = $settings['upload_defaults_by_user'][(string) $userId];
        } elseif (is_array($settings['upload_defaults'] ?? null)) {
            $raw = $settings['upload_defaults'];
        }

        $templateId = is_array($raw) && is_string($raw['template_id'] ?? null) && $raw['template_id'] !== ''
            ? (string) $raw['template_id']
            : 'auto';

        if (! in_array($templateId, ['auto', 'freeform'], true) && ! LabelOcrTemplate::query()->where('template_id', $templateId)->exists()) {
            $templateId = 'auto';
        }

        $modelId = null;
        if (is_array($raw) && isset($raw['model_id']) && is_numeric($raw['model_id'])) {
            $candidate = LabelOcrModel::find((int) $raw['model_id']);
            if ($this->isModelUsable($candidate)) {
                $modelId = $candidate->id;
            }
        }

        return [
            'template_id' => $templateId,
            'model_id' => $modelId,
            'is_custom' => $templateId !== 'auto' || $modelId !== null,
        ];
    }

    /**
     * Lưu cấu hình mặc định custom (Loại phiếu + Mô hình OCR) vào _settings.json.
     *
     * @return array{template_id: string, model_id: ?int, is_custom: bool}
     */
    public function saveUploadDefaults(
        ?int $userId,
        string $templateId,
        ?int $modelId,
        bool $saveAsGlobal = false
    ): array {
        $cleanTemplateId = trim($templateId) !== '' ? trim($templateId) : 'auto';
        $cleanModelId = ($modelId !== null && $modelId > 0) ? $modelId : null;

        $entry = [
            'template_id' => $cleanTemplateId,
            'model_id' => $cleanModelId,
        ];

        $settings = $this->readSettings();
        if ($userId !== null) {
            if (! is_array($settings['upload_defaults_by_user'] ?? null)) {
                $settings['upload_defaults_by_user'] = [];
            }
            $settings['upload_defaults_by_user'][(string) $userId] = $entry;
        }

        if ($saveAsGlobal || $userId === null) {
            $settings['upload_defaults'] = $entry;
        }

        $this->writeSettings($settings);

        return $this->getUploadDefaults($userId);
    }

    public function isModelUsable(?LabelOcrModel $model): bool
    {
        if ($model === null || ! $model->enabled) {
            return false;
        }

        if ($model->kind === 'online' && ! $this->isOnlineAllowed()) {
            return false;
        }

        return true;
    }

    public function resolveDefaultModel(
        ?string $templateId = null,
        ?string $fieldType = null,
        ?int $requestedModelId = null,
        ?int $userId = null
    ): ?LabelOcrModel {
        if ($requestedModelId !== null) {
            $requested = LabelOcrModel::find($requestedModelId);
            if ($this->isModelUsable($requested)) {
                return $requested;
            }
        }

        if ($templateId !== null && $templateId !== '' && $templateId !== 'auto') {
            $typesToTry = $fieldType !== null ? [$fieldType] : ['text_block', 'text_line', 'number'];
            foreach ($typesToTry as $type) {
                $default = LabelOcrModelDefault::query()
                    ->with('model')
                    ->where('template_id', $templateId)
                    ->where('field_type', $type)
                    ->first();
                if ($this->isModelUsable($default?->model)) {
                    return $default->model;
                }
            }
        }

        $customModelId = $this->getUploadDefaults($userId)['model_id'];
        if ($customModelId !== null) {
            $customModel = LabelOcrModel::find($customModelId);
            if ($this->isModelUsable($customModel)) {
                return $customModel;
            }
        }

        $localFallback = $this->resolveFallbackLocalModel();
        if ($localFallback !== null) {
            return $localFallback;
        }

        if ($this->isOnlineAllowed()) {
            $onlineModels = LabelOcrModel::query()
                ->where('enabled', true)
                ->where('kind', 'online')
                ->orderBy('id')
                ->get();

            return $onlineModels->first(fn (LabelOcrModel $m) => $this->hasApiKey($m))
                ?? $onlineModels->first();
        }

        return null;
    }

    public function resolveFallbackLocalModel(?LabelOcrModel $model = null): ?LabelOcrModel
    {
        if ($model !== null) {
            $fallback = $model->fallbackModel;
            if ($fallback !== null && $fallback->enabled && $fallback->kind === 'local') {
                return $fallback;
            }
        }

        return LabelOcrModel::query()
            ->where('enabled', true)
            ->where('kind', 'local')
            ->orderBy('id')
            ->first();
    }

    public function hasApiKey(LabelOcrModel $model): bool
    {
        if (! empty($model->secret)) {
            return true;
        }

        if ($model->provider === 'llamaparse') {
            return $this->canUseEnvLlamaKey($model->config ?? [])
                && trim((string) config('services.ocr.llama_cloud_api_key', '')) !== '';
        }

        return false;
    }

    /** Host LlamaCloud chính thức được phép nhận LLAMA_CLOUD_API_KEY từ biến môi trường. */
    public const LLAMA_OFFICIAL_HOSTS = ['api.cloud.llamaindex.ai', 'api.cloud.eu.llamaindex.ai'];

    public function effectiveEndpoint(string $provider, array $config): string
    {
        $ep = rtrim(trim((string) ($config['endpoint'] ?? '')), '/');
        if ($ep !== '') {
            return $ep;
        }

        return match ($provider) {
            'llamaparse' => 'https://api.cloud.llamaindex.ai',
            'openai_compatible' => 'https://generativelanguage.googleapis.com/v1beta/openai',
            default => 'http://127.0.0.1:8000/v1',
        };
    }

    public function endpointHost(string $endpoint): string
    {
        $parts = parse_url($endpoint);

        return is_array($parts)
            ? strtolower(($parts['scheme'] ?? '') . '://' . trim((string) ($parts['host'] ?? ''), '[]') . ':' . ($parts['port'] ?? ''))
            : '';
    }

    /**
     * Chỉ dùng API key LlamaCloud dùng chung (env) khi endpoint là máy chủ LlamaCloud chính thức,
     * tránh việc đổi endpoint để gửi key ra máy chủ lạ.
     */
    public function canUseEnvLlamaKey(array $config): bool
    {
        $host = strtolower((string) parse_url($this->effectiveEndpoint('llamaparse', $config), PHP_URL_HOST));
        $scheme = strtolower((string) parse_url($this->effectiveEndpoint('llamaparse', $config), PHP_URL_SCHEME));

        return $scheme === 'https' && in_array($host, self::LLAMA_OFFICIAL_HOSTS, true);
    }

    /**
     * Kiểm tra endpoint mô hình chống SSRF cơ bản: chỉ http/https, không kèm user:pass,
     * chặn dải link-local / cloud metadata (169.254.0.0/16, fe80::/10, metadata.*).
     * Trả về thông báo lỗi hoặc null nếu hợp lệ. (Cố ý cho phép 127.0.0.1/LAN vì local_openai chạy nội bộ.)
     */
    public function validateEndpoint(?string $endpoint): ?string
    {
        $endpoint = trim((string) $endpoint);
        if ($endpoint === '') {
            return null;
        }

        $parts = parse_url($endpoint);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return 'Endpoint URL không hợp lệ (cần dạng http(s)://máy-chủ[:cổng]/đường-dẫn).';
        }
        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'Endpoint chỉ chấp nhận giao thức http:// hoặc https://.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Endpoint không được chứa thông tin đăng nhập (user:pass@).';
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP) === false && ip2long($host) !== false) {
            return 'Endpoint sử dụng định dạng IP không hợp lệ.';
        }
        if (in_array($host, ['metadata', 'metadata.google.internal', 'metadata.azure.com', 'instance-data'], true)) {
            return 'Endpoint trỏ tới dịch vụ metadata nội bộ — không được phép.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $ips = @gethostbynamel($host) ?: [];
            if (function_exists('dns_get_record')) {
                $aaaa = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $rec) {
                        if (is_array($rec) && ! empty($rec['ipv6'])) {
                            $ips[] = (string) $rec['ipv6'];
                        }
                    }
                }
            }
        }

        foreach ($ips as $ip) {
            if ($this->isForbiddenIp($ip)) {
                return 'Endpoint trỏ tới dải địa chỉ link-local / metadata (169.254.x.x) — không được phép.';
            }
        }

        return null;
    }

    private function isForbiddenIp(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 4) {
            return $this->isForbiddenIpv4Bytes($packed);
        }

        if (strlen($packed) === 16) {
            if ($packed === str_repeat("\x00", 16)) {
                return true;
            }
            // IPv4-mapped IPv6 ::ffff:a.b.c.d
            if (substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff") {
                return $this->isForbiddenIpv4Bytes(substr($packed, 12, 4));
            }
            // Link-local fe80::/10
            if (ord($packed[0]) === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) {
                return true;
            }
            // AWS IPv6 IMDS
            $awsImds = @inet_pton('fd00:ec2::254');

            return $awsImds !== false && $packed === $awsImds;
        }

        return true;
    }

    private function isForbiddenIpv4Bytes(string $bytes): bool
    {
        $b0 = ord($bytes[0]);
        $b1 = ord($bytes[1]);

        return $b0 === 0 || ($b0 === 169 && $b1 === 254);
    }

    /**
     * Đóng gói cấu hình gửi từ Laravel sang Python ocr_service (không bao giờ trả về trình duyệt hay ghi log).
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function buildServiceConfig(LabelOcrModel $model, array $extra = []): array
    {
        $model->loadMissing('fallbackModel');

        $effectiveSecret = $model->secret;
        if (empty($effectiveSecret) && $model->provider === 'llamaparse' && $this->canUseEnvLlamaKey($model->config ?? [])) {
            $envKey = trim((string) config('services.ocr.llama_cloud_api_key', ''));
            if ($envKey !== '') {
                $effectiveSecret = $envKey;
            }
        }

        $payload = [
            'id' => $model->id,
            'name' => $model->name,
            'provider' => $model->provider,
            'kind' => $model->kind,
            'config' => $model->config ?? [],
            'secret' => $effectiveSecret,
            'rate_limit_per_min' => $model->rate_limit_per_min,
            'skip_pii_online' => $this->isPiiBlockedOnline(),
        ];

        $fallback = $model->fallbackModel;
        if ($fallback !== null && $fallback->enabled && $fallback->id !== $model->id) {
            $payload['fallback'] = [
                'id' => $fallback->id,
                'name' => $fallback->name,
                'provider' => $fallback->provider,
                'kind' => $fallback->kind,
                'config' => $fallback->config ?? [],
                'secret' => $fallback->secret,
            ];
        }

        return array_merge($payload, $extra);
    }

    public function isPiiBlockedOnline(): bool
    {
        return (bool) config('services.ocr.block_pii_online', false);
    }

    public function isFieldBlockedFromOnline(?LabelOcrTemplate $template, string $fieldKey, string $templateId): bool
    {
        if (! $this->isPiiBlockedOnline()) {
            return false;
        }

        if ($this->permissions->isRosterTemplate($templateId, $template?->kind)) {
            return true;
        }

        return $this->statusService->isFieldPii($template, $fieldKey, $templateId);
    }

    /**
     * @return array<int, string>
     */
    public function getPiiFieldKeys(?LabelOcrTemplate $template, string $templateId): array
    {
        if ($this->permissions->isRosterTemplate($templateId, $template?->kind)) {
            return ['*'];
        }

        if ($template === null || ! is_array($template->schema)) {
            return [];
        }

        $keys = [];
        foreach (($template->schema['fields'] ?? []) as $field) {
            if (! is_array($field) || empty($field['id'])) {
                continue;
            }
            $id = (string) $field['id'];
            if (! empty($field['pii']) || $this->statusService->isFieldPii($template, $id, $templateId)) {
                $keys[] = $id;
            }
        }

        return array_values(array_unique($keys));
    }

    public function recordUsage(int $modelId, int $calls = 1, int $images = 1): void
    {
        $usage = LabelOcrUsage::firstOrCreate(
            ['model_id' => $modelId, 'day' => today()->toDateString()],
            ['calls' => 0, 'images' => 0]
        );

        if ($calls > 0) {
            $usage->increment('calls', $calls);
        }
        if ($images > 0) {
            $usage->increment('images', $images);
        }
    }

    public function consumeRateLimit(LabelOcrModel $model): bool
    {
        if ($model->kind !== 'online' || ! $model->rate_limit_per_min) {
            return true;
        }

        return RateLimiter::attempt(
            'ocr-model:' . $model->id,
            $model->rate_limit_per_min,
            static fn () => true,
            60
        );
    }
}
