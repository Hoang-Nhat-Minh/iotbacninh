<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Support\UnicodeNormalizer;
use Illuminate\Support\Facades\DB;

class OcrTemplateSyncService
{
    public function __construct(
        private readonly OcrServiceClient $client
    ) {}

    /**
     * Đồng bộ danh sách mẫu phiếu từ dịch vụ OCR Python vào bảng label_ocr_templates.
     * Giữ nguyên mọi phiên bản cũ; chỉ cập nhật nếu trùng (template_id, version).
     *
     * @return array{total: int, created: int, updated: int}
     */
    public function sync(): array
    {
        $payload = $this->client->listTemplates();
        $items = $payload['templates'] ?? $payload;

        if (! is_array($items) || ! array_is_list($items)) {
            throw new OcrServiceException('Định dạng danh sách mẫu từ dịch vụ OCR không hợp lệ.');
        }

        $created = 0;
        $updated = 0;
        $now = now();

        DB::transaction(function () use ($items, $now, &$created, &$updated): void {
            foreach ($items as $item) {
                if (! is_array($item) || empty($item['template_id'])) {
                    continue;
                }

                $templateId = (string) $item['template_id'];
                $version = (string) ($item['version'] ?? '1.0');
                $kind = in_array(($item['kind'] ?? 'questionnaire'), ['questionnaire', 'roster'], true)
                    ? (string) $item['kind']
                    : 'questionnaire';
                $title = UnicodeNormalizer::nfc((string) ($item['title'] ?? $templateId)) ?? $templateId;
                $audience = isset($item['audience']) ? UnicodeNormalizer::nfc((string) $item['audience']) : null;
                $pages = max(1, (int) ($item['pages'] ?? 1));
                $schema = is_array($item['schema'] ?? null) ? $item['schema'] : $item;

                $existing = LabelOcrTemplate::query()
                    ->where('template_id', $templateId)
                    ->where('version', $version)
                    ->first();

                if ($existing !== null) {
                    $existingSchema = is_array($existing->schema) ? $existing->schema : [];
                    if (! empty($existingSchema['custom']) || ! empty($existingSchema['custom_edited'])) {
                        continue;
                    }
                    $existing->fill([
                        'kind' => $kind,
                        'title' => $title,
                        'audience' => $audience,
                        'pages' => $pages,
                        'schema' => $schema,
                        'synced_at' => $now,
                    ]);
                    $existing->save();
                    $updated++;
                } else {
                    LabelOcrTemplate::create([
                        'template_id' => $templateId,
                        'version' => $version,
                        'kind' => $kind,
                        'title' => $title,
                        'audience' => $audience,
                        'pages' => $pages,
                        'schema' => $schema,
                        'synced_at' => $now,
                    ]);
                    $created++;
                }
            }
        });

        return [
            'total' => $created + $updated,
            'created' => $created,
            'updated' => $updated,
        ];
    }
}
