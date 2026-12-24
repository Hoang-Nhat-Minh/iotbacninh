<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrFieldEvent;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Support\UnicodeNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Dựng lại khung chữ (words, field_bboxes) của các trang đã OCR bằng LlamaParse từ dữ liệu thô
 * dịch vụ OCR đã lưu, không gọi lại LlamaParse. Chữ và trạng thái duyệt giữ nguyên.
 */
class OcrBoxRecomputeService
{
    public const FEATURE = 'reuse_raw';

    public function __construct(
        private readonly OcrServiceClient $client,
        private readonly OcrFormStatusService $statusService,
        private readonly OcrModelService $modelService,
        private readonly OcrReocrPayloadBuilder $payloadBuilder
    ) {}

    /**
     * Dịch vụ cũ bỏ qua cờ reuse_raw và gọi LlamaParse thật (tốn lượt), nên phải hỏi trước.
     */
    public function serviceSupportsReuse(): bool
    {
        $health = $this->client->health();

        return in_array(self::FEATURE, (array) ($health['features'] ?? []), true);
    }

    /**
     * Với $updateText, trường chưa ai sửa/duyệt mà chữ đọc lại khác chữ đã lưu (cách chia chữ vào ô
     * đã sửa) được thay cả chữ lẫn khung, ghi một sự kiện `ocr`; trường đã sửa/duyệt thì vẫn giữ nguyên.
     *
     * @return array{status: string, updated: int, text_updated: int, unchanged: int, text_changed: int, message: ?string}
     */
    public function recomputePage(LabelOcrForm $form, LabelOcrPage $page, bool $dryRun = false, bool $updateText = false): array
    {
        $stats = ['status' => 'ok', 'updated' => 0, 'text_updated' => 0, 'unchanged' => 0, 'text_changed' => 0, 'message' => null];

        $template = $this->statusService->getTemplateForForm($form);
        $pageFields = $form->fields()
            ->where('page_no', $page->page_no)
            ->withExists(['events as has_human_edit' => fn ($q) => $q->whereIn('action', ['edit', 'review', 'restore'])])
            ->orderBy('id')
            ->get();
        $models = LabelOcrModel::query()
            ->whereIn('id', $pageFields->pluck('ocr_model_id')->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        $fields = $pageFields->filter(function (LabelOcrField $f) use ($models, $template): bool {
            if ($models->get($f->ocr_model_id)?->provider !== 'llamaparse') {
                return false;
            }
            $def = $this->statusService->resolveFieldView($template, $f->field_key);

            return ($def['type'] ?? null) !== 'signature';
        })->values();

        if ($fields->isEmpty()) {
            return array_merge($stats, ['status' => 'skipped', 'message' => 'Không có trường nào OCR bằng LlamaParse.']);
        }

        $disk = Storage::disk('ocr');
        if (empty($page->aligned_path) || ! $disk->exists($page->aligned_path)) {
            return array_merge($stats, ['status' => 'skipped', 'message' => 'Không có ảnh đã căn của trang.']);
        }

        // Không gửi API key: ở chế độ này dịch vụ không được gọi LlamaParse.
        $config = $this->modelService->buildServiceConfig($models->get($fields->first()->ocr_model_id));
        unset($config['secret'], $config['fallback'], $config['local_fallback']);

        $payload = $this->payloadBuilder->build($form, $template, $page, (int) $page->page_no, $fields, $config);
        $payload['reuse_raw'] = '1';
        $payload['expected_text'] = is_array($page->meta) ? (string) ($page->meta['markdown'] ?? '') : '';

        try {
            $response = $this->client->reocr($payload, $disk->path($page->aligned_path), basename($page->aligned_path));
        } catch (OcrServiceException $e) {
            if (($e->details['raw_missing'] ?? false) === true) {
                return array_merge($stats, ['status' => 'no_raw', 'message' => 'Dịch vụ OCR không còn dữ liệu thô của trang này.']);
            }
            throw $e;
        }

        if (empty($response['raw_key'])) {
            throw new OcrServiceException(
                'Dịch vụ OCR không xác nhận đã dùng dữ liệu thô; dừng lại để không tốn lượt LlamaParse.',
                0,
                ['abort' => true]
            );
        }

        $results = collect($response['results'] ?? [])
            ->filter(fn ($r) => is_array($r) && ! empty($r['field_key']))
            ->keyBy('field_key');

        $changedFields = [];
        $textUpdates = [];
        $boxes = [];
        foreach ($fields as $field) {
            $res = $results->get($field->field_key);
            if (! is_array($res)) {
                $stats['unchanged']++;

                continue;
            }

            // Khung chỉ khớp với đúng chữ đã đọc ra lần đó: chữ khác thì bỏ qua (trừ khi được phép thay chữ).
            $newText = $this->fold((string) ($res['text'] ?? ''));
            $sameText = $newText === $this->fold((string) $field->ocr_text) || $newText === $this->fold((string) $field->value);
            if (! $sameText) {
                $untouched = $field->status !== 'approved' && ! $field->has_human_edit;
                if (! $updateText || ! $untouched) {
                    $stats['text_changed']++;

                    continue;
                }
            }

            $bn = $res['bbox_norm'] ?? null;
            if (is_array($bn) && count($bn) === 4) {
                $bn = array_map('floatval', array_values($bn));
                if ($bn[2] > 0 && $bn[3] > 0) {
                    $boxes[$field->field_key] = $bn;
                }
            }

            $words = is_array($res['words'] ?? null) ? array_values($res['words']) : [];
            foreach ($words as &$word) {
                if (is_array($word) && isset($word['grounding'])) {
                    $word['variant'] = 'aligned';
                }
            }
            unset($word);

            if (! $sameText) {
                $textUpdates[] = [$field, UnicodeNormalizer::nfc((string) ($res['text'] ?? '')), $words, $res['ink_ratios'] ?? null];
                $stats['text_updated']++;

                continue;
            }

            if ($words === [] || $words == $field->words) {
                $stats['unchanged']++;

                continue;
            }

            $field->words = $words;
            $changedFields[] = $field;
            $stats['updated']++;
        }

        $meta = is_array($page->meta) ? $page->meta : [];
        $oldBoxes = is_array($meta['field_bboxes'] ?? null) ? $meta['field_bboxes'] : [];
        $newBoxes = array_merge($oldBoxes, $boxes);
        $boxesChanged = $newBoxes != $oldBoxes;

        if (! $dryRun && ($changedFields !== [] || $textUpdates !== [] || $boxesChanged)) {
            $rawKey = (string) $response['raw_key'];
            DB::transaction(function () use ($changedFields, $textUpdates, $boxesChanged, $page, $meta, $newBoxes, $rawKey): void {
                foreach ($changedFields as $field) {
                    // Chỉ đổi khung, không phải một lần sửa nội dung.
                    $field->timestamps = false;
                    $field->save();
                }
                foreach ($textUpdates as [$field, $text, $words, $inkRatios]) {
                    $oldValue = $field->value;
                    $field->value = $text;
                    $field->value_delta = null;
                    $field->words = $words;
                    if (is_array($inkRatios)) {
                        $field->ink_ratios = $inkRatios;
                    }
                    $field->save();
                    LabelOcrFieldEvent::create([
                        'field_id' => $field->id,
                        'user_id' => null,
                        'action' => 'ocr',
                        'old_value' => $oldValue,
                        'new_value' => $text,
                        'meta' => ['model_id' => $field->ocr_model_id, 'recompute' => true, 'raw_key' => $rawKey],
                    ]);
                }
                if ($boxesChanged) {
                    $meta['field_bboxes'] = $newBoxes;
                    $page->meta = $meta;
                    $page->save();
                }
            });
        }

        return $stats;
    }

    private function fold(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', UnicodeNormalizer::nfc($text)));
    }
}
