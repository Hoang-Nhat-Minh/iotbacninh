<?php

namespace App\Services\Ocr;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class OcrServiceClient
{
    private string $baseUrl;

    private string $token;

    private int $timeout;

    private int $connectTimeout;

    public function __construct(
        ?string $baseUrl = null,
        ?string $token = null,
        ?int $timeout = null,
        ?int $connectTimeout = null
    ) {
        $this->baseUrl = rtrim($baseUrl ?? (string) config('services.ocr.base_url', 'http://127.0.0.1:9060'), '/');
        $this->token = $token ?? (string) config('services.ocr.token', '');
        $this->timeout = $timeout ?? (int) config('services.ocr.timeout', 60);
        $this->connectTimeout = $connectTimeout ?? (int) config('services.ocr.connect_timeout', 5);
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Kiểm tra trạng thái hoạt động của dịch vụ OCR Python.
     */
    public function health(): array
    {
        $response = $this->sendGet('/v1/health', 5, 0);

        return $this->decodeJsonResponse($response, '/v1/health');
    }

    /**
     * Trả thông tin chẩn đoán kết nối tới dịch vụ OCR Python.
     *
     * @return array{ok: bool, base_url: string, latency_ms: int, detail: ?array, error: ?string}
     */
    public function diagnoseHealth(): array
    {
        $started = microtime(true);

        try {
            $data = $this->health();
            $latencyMs = (int) round((microtime(true) - $started) * 1000);
            $ok = array_key_exists('ok', $data)
                ? (bool) $data['ok']
                : (($data['status'] ?? 'ok') !== 'error');

            return [
                'ok' => $ok,
                'base_url' => $this->baseUrl,
                'latency_ms' => $latencyMs,
                'detail' => $data,
                'error' => null,
            ];
        } catch (OcrServiceException $e) {
            $latencyMs = (int) round((microtime(true) - $started) * 1000);

            return [
                'ok' => false,
                'base_url' => $this->baseUrl,
                'latency_ms' => $latencyMs,
                'detail' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    public function isHealthy(): bool
    {
        return $this->diagnoseHealth()['ok'];
    }

    /**
     * Lấy danh sách mẫu phiếu và schema trường từ ocr_service.
     */
    public function listTemplates(): array
    {
        $response = $this->sendGet('/v1/templates', $this->timeout, 2);

        return $this->decodeJsonResponse($response, '/v1/templates');
    }

    /**
     * Tải ảnh trang mẫu PNG từ ocr_service.
     */
    public function getTemplatePageImage(string $templateId, int $pageNo): string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/i', $templateId)) {
            throw new OcrServiceException('Mã mẫu phiếu không hợp lệ.');
        }

        $pageNo = max(1, $pageNo);
        $path = "/v1/templates/{$templateId}/pages/{$pageNo}.png";
        $response = $this->sendGet($path, $this->timeout, 1);

        $this->assertSuccessful($response, $path);

        return $response->body();
    }

    /**
     * Render 1 trang PDF thành ảnh PNG 200 DPI thông qua ocr_service.
     */
    public function renderPdfPage(string $pdfPath, int $pageNo, string $originalFilename = 'document.pdf'): string
    {
        $timeout = max($this->timeout, 60);
        $response = $this->sendMultipart(
            '/v1/pdf/page',
            'file',
            $pdfPath,
            $originalFilename,
            [['name' => 'page_no', 'contents' => (string) max(1, $pageNo)]],
            $timeout
        );

        $this->assertSuccessful($response, '/v1/pdf/page');

        return $response->body();
    }

    /**
     * Gửi file ảnh/PDF trang để nhận diện mẫu, căn chỉnh và OCR.
     */
    public function processFile(
        string $filePath,
        string $originalFilename,
        ?string $templateHint = null,
        ?array $modelConfig = null,
        ?int $ocrJobId = null,
        ?array $templateSchema = null
    ): array {
        $multipart = [];

        if ($templateHint !== null && $templateHint !== '') {
            $multipart[] = ['name' => 'template_hint', 'contents' => $templateHint];
        }

        if ($ocrJobId !== null && $ocrJobId > 0) {
            $multipart[] = ['name' => 'ocr_job_id', 'contents' => (string) $ocrJobId];
        }

        if ($templateSchema !== null && ! empty($templateSchema)) {
            $multipart[] = [
                'name' => 'template_schema',
                'contents' => json_encode($templateSchema, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
        }

        if ($modelConfig !== null) {
            $multipart[] = [
                'name' => 'model_config',
                'contents' => json_encode($modelConfig, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
        }

        $isOnline = ($modelConfig['kind'] ?? null) === 'online' || ($modelConfig['provider'] ?? null) === 'llamaparse';
        $timeout = $isOnline ? max($this->timeout, 240) : max($this->timeout, 120);
        $response = $this->sendMultipart('/v1/process', 'file', $filePath, $originalFilename, $multipart, $timeout);

        return $this->decodeJsonResponse($response, '/v1/process');
    }

    /**
     * Gửi tệp .docx lên Python ocr_service để trích xuất tự động cấu trúc câu hỏi (không dùng LibreOffice).
     */
    public function parseTemplateDocx(string $filePath, string $originalFilename = 'template.docx'): array
    {
        $response = $this->sendMultipart(
            '/v1/templates/parse-docx',
            'file',
            $filePath,
            $originalFilename,
            [],
            max($this->timeout, 45)
        );

        return $this->decodeJsonResponse($response, '/v1/templates/parse-docx');
    }

    /**
     * Lấy tiến độ chi tiết theo từng trang của các tác vụ đang chạy từ Python ocr_service.
     *
     * @param  array<int, int|string>  $jobIds
     * @return array<string, array{progress?: int, stage?: string, pages_done?: int, total_pages?: int}>
     */
    public function getJobsProgress(array $jobIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $jobIds),
            static fn (int $id) => $id > 0
        )));

        if (empty($ids)) {
            return [];
        }

        try {
            $response = $this->request(2)->get('/v1/progress', [
                'job_ids' => implode(',', $ids),
            ]);
            if (! $response->successful()) {
                return [];
            }

            $decoded = json_decode($response->body(), true);

            return is_array($decoded['jobs'] ?? null) ? $decoded['jobs'] : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Gửi yêu cầu OCR lại theo trang hoặc từng trường.
     */
    public function reocr(array $payload, ?string $imagePath = null, string $filename = 'page.png'): array
    {
        $cfg = is_array($payload['model_config'] ?? null) ? $payload['model_config'] : [];
        $isOnline = ($cfg['kind'] ?? null) === 'online' || ($cfg['provider'] ?? null) === 'llamaparse';
        $timeout = $isOnline ? max($this->timeout, 180) : null;

        if ($imagePath !== null) {
            $multipart = [];
            foreach ($payload as $key => $value) {
                $multipart[] = [
                    'name' => (string) $key,
                    'contents' => is_array($value)
                        ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                        : (string) $value,
                ];
            }

            $response = $this->sendMultipart('/v1/ocr', 'image', $imagePath, $filename, $multipart, $timeout);
        } else {
            try {
                $response = $this->request($timeout)->post('/v1/ocr', $payload);
            } catch (ConnectionException $e) {
                throw $this->connectionException($e, $timeout);
            }
        }

        return $this->decodeJsonResponse($response, '/v1/ocr');
    }

    /**
     * Kiểm tra kết nối và tính hợp lệ của API key / cấu hình mô hình (không tốn credit parse).
     */
    public function verifyModel(array $modelConfig): array
    {
        try {
            $response = $this->request(30)->post('/v1/models/verify', [
                'model_config' => $modelConfig,
            ]);
        } catch (ConnectionException $e) {
            throw $this->connectionException($e, 30);
        }

        return $this->decodeJsonResponse($response, '/v1/models/verify');
    }

    /**
     * Thử nghiệm cấu hình mô hình OCR trên một ảnh mẫu.
     */
    public function testModel(array $modelConfig, string $imagePath, string $originalFilename = 'test.png'): array
    {
        $multipart = [
            [
                'name' => 'model_config',
                'contents' => json_encode($modelConfig, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ],
        ];

        $timeout = (($modelConfig['provider'] ?? null) === 'llamaparse') ? max($this->timeout, 120) : null;
        $response = $this->sendMultipart('/v1/models/test', 'file', $imagePath, $originalFilename, $multipart, $timeout);

        return $this->decodeJsonResponse($response, '/v1/models/test');
    }

    public function exportDocx(string $templateId, array $payload): string
    {
        return $this->postBinary('/v1/export/docx', array_merge($payload, ['template_id' => $templateId]));
    }

    /**
     * Endpoint riêng (không phải cờ trong payload) để dịch vụ OCR bản cũ báo lỗi 404
     * thay vì trả về file Word không bôi màu, trông như đã duyệt.
     */
    public function exportDraftDocx(string $templateId, array $payload): string
    {
        return $this->postBinary('/v1/export/docx-draft', array_merge($payload, ['template_id' => $templateId]));
    }

    public function exportXlsx(array $payload): string
    {
        return $this->postBinary('/v1/export/xlsx', $payload);
    }

    public function exportTraining(array $payload): string
    {
        return $this->postBinary('/v1/export/training', $payload);
    }

    private function request(?int $timeout = null): PendingRequest
    {
        $headers = ['Accept' => 'application/json'];
        if ($this->token !== '') {
            $headers['X-OCR-Token'] = $this->token;
        }

        return Http::baseUrl($this->baseUrl)
            ->withHeaders($headers)
            ->connectTimeout($this->connectTimeout)
            ->timeout($timeout ?? $this->timeout);
    }

    private function sendGet(string $path, int $timeout, int $retries): Response
    {
        try {
            $pending = $this->request($timeout);
            if ($retries > 0) {
                $pending = $pending->retry($retries, 200, null, false);
            }

            return $pending->get($path);
        } catch (ConnectionException $e) {
            throw new OcrServiceException('Không thể kết nối tới dịch vụ OCR tại ' . $this->baseUrl, 0, null, $e);
        }
    }

    private function sendMultipart(
        string $path,
        string $fileField,
        string $filePath,
        string $filename,
        array $fields,
        ?int $timeout = null
    ): Response {
        $stream = fopen($filePath, 'rb');
        if ($stream === false) {
            throw new OcrServiceException('Không thể mở tệp tạm để gửi sang dịch vụ OCR.');
        }

        try {
            $pending = $this->request($timeout)->attach($fileField, $stream, $filename);

            return $pending->post($path, $fields);
        } catch (ConnectionException $e) {
            throw $this->connectionException($e, $timeout);
        } finally {
            fclose($stream);
        }
    }

    private function postBinary(string $path, array $payload): string
    {
        try {
            $response = $this->request()
                ->withHeaders(['Accept' => '*/*'])
                ->post($path, $payload);
        } catch (ConnectionException $e) {
            throw new OcrServiceException('Không thể kết nối tới dịch vụ OCR khi xuất dữ liệu.', 0, null, $e);
        }

        $this->assertSuccessful($response, $path);

        return $response->body();
    }

    private function decodeJsonResponse(Response $response, string $endpoint): array
    {
        $this->assertSuccessful($response, $endpoint);

        $data = json_decode($response->body(), true);
        if (! is_array($data)) {
            throw new OcrServiceException("Phản hồi JSON không hợp lệ từ dịch vụ OCR ({$endpoint}).", $response->status());
        }

        return $data;
    }

    private function assertSuccessful(Response $response, string $endpoint): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $json = $response->json();
        $detail = is_array($json) ? ($json['detail'] ?? $json['message'] ?? null) : null;
        $detailText = is_string($detail) ? mb_substr($detail, 0, 200) : null;

        $message = match ($status) {
            401, 403 => 'Dịch vụ OCR từ chối xác thực token (kiểm tra OCR_SERVICE_TOKEN).',
            404 => "Không tìm thấy endpoint {$endpoint} trên dịch vụ OCR.",
            default => "Dịch vụ OCR trả về lỗi HTTP {$status} tại {$endpoint}" . ($detailText ? ": {$detailText}" : '.'),
        };

        throw new OcrServiceException($message, $status, is_array($json) ? $json : null);
    }

    private function connectionException(ConnectionException $e, ?int $timeout = null): OcrServiceException
    {
        $msg = strtolower($e->getMessage());
        $effectiveTimeout = $timeout ?? $this->timeout;
        if (str_contains($msg, 'timed out') || str_contains($msg, 'curl error 28')) {
            return new OcrServiceException(
                "Hết thời gian chờ dịch vụ OCR ({$this->baseUrl}) phản hồi (timeout {$effectiveTimeout}s).",
                0,
                null,
                $e
            );
        }

        return new OcrServiceException(
            "Không thể kết nối tới dịch vụ OCR nội bộ ({$this->baseUrl}). Kiểm tra dịch vụ ocr_service đã chạy chưa (không phải lỗi API key).",
            0,
            null,
            $e
        );
    }
}
