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

    /**
     * Kiểm tra trạng thái hoạt động của dịch vụ OCR Python.
     */
    public function health(): array
    {
        $response = $this->sendGet('/v1/health', 5, 0);

        return $this->decodeJsonResponse($response, '/v1/health');
    }

    public function isHealthy(): bool
    {
        try {
            $data = $this->health();

            if (array_key_exists('ok', $data)) {
                return (bool) $data['ok'];
            }

            return ($data['status'] ?? 'ok') !== 'error';
        } catch (OcrServiceException) {
            return false;
        }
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
        $path = "/v1/templates/{$templateId}/pages/{$pageNo}.png";
        $response = $this->sendGet($path, $this->timeout, 1);

        $this->assertSuccessful($response, $path);

        return $response->body();
    }

    /**
     * Gửi file ảnh/PDF trang để nhận diện mẫu, căn chỉnh và OCR.
     */
    public function processFile(
        string $filePath,
        string $originalFilename,
        ?string $templateHint = null,
        ?array $modelConfig = null
    ): array {
        $multipart = [];

        if ($templateHint !== null && $templateHint !== '') {
            $multipart[] = ['name' => 'template_hint', 'contents' => $templateHint];
        }

        if ($modelConfig !== null) {
            $multipart[] = [
                'name' => 'model_config',
                'contents' => json_encode($modelConfig, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ];
        }

        $response = $this->sendMultipart('/v1/process', 'file', $filePath, $originalFilename, $multipart);

        return $this->decodeJsonResponse($response, '/v1/process');
    }

    /**
     * Gửi yêu cầu OCR lại theo trang hoặc từng trường.
     */
    public function reocr(array $payload, ?string $imagePath = null, string $filename = 'page.png'): array
    {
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

            $response = $this->sendMultipart('/v1/ocr', 'image', $imagePath, $filename, $multipart);
        } else {
            try {
                $response = $this->request()->post('/v1/ocr', $payload);
            } catch (ConnectionException $e) {
                throw new OcrServiceException('Không thể kết nối tới dịch vụ OCR.', 0, null, $e);
            }
        }

        return $this->decodeJsonResponse($response, '/v1/ocr');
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

        $response = $this->sendMultipart('/v1/models/test', 'file', $imagePath, $originalFilename, $multipart);

        return $this->decodeJsonResponse($response, '/v1/models/test');
    }

    public function exportDocx(string $templateId, array $payload): string
    {
        return $this->postBinary('/v1/export/docx', array_merge($payload, ['template_id' => $templateId]));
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
        array $fields
    ): Response {
        $stream = fopen($filePath, 'rb');
        if ($stream === false) {
            throw new OcrServiceException('Không thể mở tệp tạm để gửi sang dịch vụ OCR.');
        }

        try {
            $pending = $this->request()->attach($fileField, $stream, $filename);

            return $pending->post($path, $fields);
        } catch (ConnectionException $e) {
            throw new OcrServiceException('Mất kết nối tới dịch vụ OCR khi gửi tệp.', 0, null, $e);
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

        $data = $response->json();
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
}
