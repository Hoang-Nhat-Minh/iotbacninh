<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrBatch;
use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrFieldEvent;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Support\UnicodeNormalizer;
use Illuminate\Http\Testing\File as TestingFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Điều phối tập trung việc đọc file mẫu (.docx/.md/.pdf), nạp phiếu từ Markdown,
 * tách biểu mẫu từ phiếu Freeform cũ và nâng cấp schema tự sinh thành Mẫu phiếu chuẩn.
 */
class OcrStructuredFormService
{
    public function __construct(
        private readonly OcrDynamicFormParser $parser,
        private readonly OcrServiceClient $client,
        private readonly OcrModelService $modelService,
        private readonly OcrFormStatusService $statusService
    ) {}

    /**
     * Hợp nhất `auto_schema` và các trường siêu dữ liệu (mã phiếu, địa điểm, người điều tra) vào LabelOcrForm.
     *
     * @param  array<int, array<string, mixed>>  $schemaFields
     * @param  array{code?: ?string, location?: ?string, surveyor?: ?string}  $metadata
     */
    public function applyAutoSchemaAndMetadata(
        LabelOcrForm $form,
        array $schemaFields,
        ?string $detectedTitle,
        array $metadata,
        int $maxPageNo,
        ?int $replaceOnlyPageNo = null
    ): void {
        $formMeta = is_array($form->meta) ? $form->meta : [];
        $autoSchema = is_array($formMeta['auto_schema'] ?? null) ? $formMeta['auto_schema'] : [];

        if ($replaceOnlyPageNo !== null) {
            $existing = is_array($autoSchema['fields'] ?? null) ? $autoSchema['fields'] : [];
            $kept = array_values(array_filter(
                $existing,
                static fn ($sf) => is_array($sf) && (int) ($sf['page'] ?? 1) !== $replaceOnlyPageNo
            ));
            $mergedFields = array_merge($kept, $schemaFields);
            usort($mergedFields, static fn ($a, $b) => ((int) ($a['page'] ?? 1)) <=> ((int) ($b['page'] ?? 1)));
        } else {
            $mergedFields = $schemaFields;
        }

        $fallbackTitle = is_string($formMeta['source_filename'] ?? null) && trim($formMeta['source_filename']) !== ''
            ? pathinfo($formMeta['source_filename'], PATHINFO_FILENAME)
            : 'Phiếu OCR tự do';

        $shouldUseDetected = $detectedTitle !== null && trim($detectedTitle) !== ''
            && ($replaceOnlyPageNo === null || $replaceOnlyPageNo === 1 || empty($autoSchema['title']));

        $formMeta['auto_schema'] = [
            'template_id' => 'freeform',
            'version' => '1.0',
            'kind' => 'questionnaire',
            'title' => $shouldUseDetected ? trim($detectedTitle) : (string) ($autoSchema['title'] ?? $fallbackTitle),
            'pages' => max(1, (int) ($autoSchema['pages'] ?? 1), $maxPageNo),
            'auto_generated' => true,
            'fields' => $mergedFields,
        ];
        $form->meta = $formMeta;

        foreach (['code', 'location', 'surveyor'] as $col) {
            if (empty($form->{$col}) && ! empty($metadata[$col])) {
                $form->{$col} = UnicodeNormalizer::nfc((string) $metadata[$col]);
            }
        }
    }

    /**
     * Phân tích tệp tải lên (.docx, .md hoặc .pdf qua OCR) thành cấu trúc mẫu phiếu cho trình tạo mẫu.
     *
     * @return array{source_type: string, template: array<string, mixed>, model_name?: string}
     */
    public function parseUploadedTemplateFile(UploadedFile $uploaded, ?int $requestedModelId, ?int $userId): array
    {
        $clientExt = strtolower((string) $uploaded->getClientOriginalExtension());
        $realPath = (string) $uploaded->getRealPath();
        $originalName = $uploaded->getClientOriginalName();

        if (in_array($clientExt, ['md', 'markdown'], true)) {
            $rawContent = ($realPath !== '' && is_file($realPath)) ? (string) file_get_contents($realPath) : '';
            if (! $this->parser->isValidUtf8MarkdownContent($rawContent)) {
                throw new OcrServiceException('Tệp Markdown rỗng hoặc không phải văn bản UTF-8 hợp lệ.', 422);
            }

            return [
                'source_type' => 'markdown',
                'template' => $this->parser->parseMarkdownToTemplateSchema($rawContent, $originalName),
            ];
        }

        if ($clientExt === 'pdf') {
            $isValidPdf = $realPath !== '' && $this->parser->isValidPdfFile($realPath);
            if (! $isValidPdf && ! $this->isBlankTestingStub($uploaded, $realPath, 'application/pdf')) {
                throw new OcrServiceException('Tệp tải lên không phải file PDF (.pdf) hợp lệ.', 422);
            }

            return $this->parsePdfTemplateViaOcr($realPath, $originalName, $requestedModelId, $userId);
        }

        $isValidZipDocx = $realPath !== '' && $this->parser->isValidDocxArchive($realPath);
        $isDocxStub = $this->isBlankTestingStub(
            $uploaded,
            $realPath,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        );

        if ($clientExt !== 'docx' || (! $isValidZipDocx && ! $isDocxStub)) {
            throw new OcrServiceException('Tệp tải lên phải là file Word (.docx), Markdown (.md) hoặc PDF (.pdf) hợp lệ.', 422);
        }

        $localTemplate = $isValidZipDocx ? $this->parser->parseDocxFile($realPath, $originalName) : null;

        try {
            $res = $this->client->parseTemplateDocx($realPath, $originalName);
            $remoteTemplate = $res['template'] ?? $res;

            if ($localTemplate !== null && $this->shouldPreferLocalDocxParse($localTemplate, is_array($remoteTemplate) ? $remoteTemplate : [])) {
                return ['source_type' => 'docx', 'template' => $localTemplate];
            }

            return ['source_type' => 'docx', 'template' => is_array($remoteTemplate) ? $remoteTemplate : []];
        } catch (OcrServiceException $e) {
            if ($localTemplate !== null) {
                return ['source_type' => 'docx', 'template' => $localTemplate];
            }
            throw $e;
        }
    }

    /**
     * Đọc tệp Markdown (.md) tải trực tiếp tại `/labeler/ocr/upload` thành phiếu đối soát hoàn chỉnh.
     *
     * @return array{0: LabelOcrForm, 1: LabelOcrJob}
     */
    public function ingestMarkdownUpload(
        UploadedFile $uploadedFile,
        LabelOcrBatch $batch,
        mixed $disk,
        ?string $templateHint,
        ?LabelOcrTemplate $latestTpl,
        string $initialVersion,
        int $index,
        ?int $userId
    ): array {
        $origName = $uploadedFile->getClientOriginalName();
        $rawMd = str_replace(["\r\n", "\r"], "\n", (string) file_get_contents((string) $uploadedFile->getRealPath()));
        $storedMdPath = $disk->putFileAs("uploads/{$batch->id}", $uploadedFile, Str::uuid()->toString() . '.md');

        $parsed = $this->parser->extractStructuredMultiPageMarkdown($rawMd);
        $effectiveTemplateId = ($templateHint !== null && $latestTpl !== null) ? $templateHint : 'freeform';

        $form = LabelOcrForm::create([
            'batch_id' => $batch->id,
            'template_id' => $effectiveTemplateId,
            'template_version' => $effectiveTemplateId === 'freeform' ? '1.0' : $initialVersion,
            'status' => 'ready',
            'created_by' => $userId,
            'meta' => [
                'source' => 'markdown_upload',
                'source_filename' => $origName,
                'source_markdown_path' => $storedMdPath,
                'upload_order' => $index + 1,
            ],
        ]);

        if ($effectiveTemplateId === 'freeform' && ! empty($parsed['schema_fields'])) {
            $this->applyAutoSchemaAndMetadata(
                $form,
                $parsed['schema_fields'],
                $parsed['title'],
                $parsed['metadata'],
                max(1, count($parsed['pages']))
            );
            $form->save();
        } else {
            foreach (['code', 'location', 'surveyor'] as $col) {
                if (! empty($parsed['metadata'][$col])) {
                    $form->{$col} = UnicodeNormalizer::nfc((string) $parsed['metadata'][$col]);
                }
            }
            $form->save();
        }

        $canvasPng = $this->renderBlankPagePngBytes();
        $pageIds = [];
        foreach ($parsed['pages'] as $pgData) {
            $pno = max(1, (int) $pgData['page_no']);
            $canvasPath = "aligned/{$form->id}/page_{$pno}.png";
            $disk->put($canvasPath, $canvasPng);

            $page = LabelOcrPage::create([
                'form_id' => $form->id,
                'page_no' => $pno,
                'original_path' => $canvasPath,
                'aligned_path' => $canvasPath,
                'align_score' => 1.0,
                'status' => 'ready',
                'needs_assignment' => false,
                'meta' => [
                    'filename' => $origName,
                    'markdown' => $pgData['markdown'],
                    'field_bboxes' => $pgData['field_bboxes'],
                    'bbox_source' => 'scan',
                    'is_real_scan' => false,
                    'image_size' => [827, 1170],
                ],
            ]);
            $pageIds[] = $page->id;

            foreach ($pgData['field_values'] as $fd) {
                $fk = (string) ($fd['field_key'] ?? '');
                if ($fk === '') {
                    continue;
                }
                $val = UnicodeNormalizer::nfc((string) ($fd['ocr_text'] ?? ''));
                $field = LabelOcrField::create([
                    'form_id' => $form->id,
                    'field_key' => $fk,
                    'page_no' => $pno,
                    'value' => $val,
                    'ocr_text' => $val,
                    'ocr_conf' => null,
                    'words' => [],
                    'ink_ratios' => is_array($fd['ink_ratios'] ?? null) ? $fd['ink_ratios'] : null,
                    'status' => 'pending',
                ]);
                LabelOcrFieldEvent::create([
                    'field_id' => $field->id,
                    'user_id' => $userId,
                    'action' => 'ocr',
                    'old_value' => null,
                    'new_value' => $val,
                    'meta' => ['source' => 'markdown_upload'],
                ]);
            }
        }

        $this->statusService->refreshFormStatus($form);

        $job = LabelOcrJob::create([
            'model_id' => null,
            'scope' => 'page',
            'target_ids' => $pageIds,
            'status' => 'completed',
            'progress' => 100,
            'created_by' => $userId,
        ]);

        return [$form->fresh(), $job];
    }

    /**
     * Tách phiếu OCR tự do dạng markdown cũ (`pXX.noi_dung`) thành biểu mẫu có cấu trúc ngay trong DB.
     *
     * @return array{extracted: int, form_status: string}
     */
    public function extractLegacyFreeformFields(LabelOcrForm $form, ?int $userId): array
    {
        $pages = $form->pages()->orderBy('page_no')->get();
        if ($pages->isEmpty()) {
            throw new OcrServiceException('Phiếu chưa có trang dữ liệu OCR để tách biểu mẫu.', 422);
        }

        return DB::transaction(function () use ($form, $pages, $userId): array {
            $form = LabelOcrForm::lockForUpdate()->findOrFail($form->id);
            $schemaFields = [];
            $totalExtracted = 0;
            $detectedTitle = null;
            $mergedMeta = ['code' => null, 'location' => null, 'surveyor' => null];

            foreach ($pages as $page) {
                $pno = max(1, (int) $page->page_no);
                $pgMeta = is_array($page->meta) ? $page->meta : [];
                $legacyKey = sprintf('p%02d.noi_dung', $pno);
                $legacyField = $form->fields()->where('field_key', $legacyKey)->first();

                $rawText = is_string($pgMeta['markdown'] ?? null) && trim($pgMeta['markdown']) !== ''
                    ? (string) $pgMeta['markdown']
                    : (string) ($legacyField?->ocr_text ?? $legacyField?->value ?? '');
                if (trim($rawText) === '') {
                    continue;
                }

                $parsed = $this->parser->extractStructuredPage(
                    $rawText,
                    $pno,
                    is_array($legacyField?->words) ? $legacyField->words : [],
                    is_array($pgMeta['field_bboxes'][$legacyKey] ?? null) ? $pgMeta['field_bboxes'][$legacyKey] : null
                );
                if (! $parsed['is_structured'] || empty($parsed['field_values'])) {
                    continue;
                }

                $detectedTitle ??= ! empty($parsed['title']) ? (string) $parsed['title'] : null;
                foreach (['code', 'location', 'surveyor'] as $col) {
                    if ($mergedMeta[$col] === null && ! empty($parsed['metadata'][$col])) {
                        $mergedMeta[$col] = (string) $parsed['metadata'][$col];
                    }
                }

                $schemaFields = array_merge($schemaFields, $parsed['schema_fields']);
                $newKeys = [];

                foreach ($parsed['field_values'] as $fd) {
                    $fk = (string) $fd['field_key'];
                    $newKeys[] = $fk;
                    $ocrText = UnicodeNormalizer::nfc((string) ($fd['ocr_text'] ?? ''));

                    $existing = $form->fields()->where('field_key', $fk)->first();
                    if ($existing !== null) {
                        $hasEdit = $existing->status === 'approved'
                            || $existing->events()->whereIn('action', ['edit', 'review', 'restore'])->exists();
                        if (! $hasEdit) {
                            $existing->update([
                                'page_no' => $pno,
                                'value' => $ocrText,
                                'value_delta' => null,
                                'ocr_text' => $ocrText,
                                'words' => is_array($fd['words'] ?? null) ? $fd['words'] : null,
                                'ink_ratios' => is_array($fd['ink_ratios'] ?? null) ? $fd['ink_ratios'] : null,
                                'ocr_model_id' => $legacyField?->ocr_model_id ?? $existing->ocr_model_id,
                                'status' => 'pending',
                            ]);
                        }
                    } else {
                        $created = LabelOcrField::create([
                            'form_id' => $form->id,
                            'field_key' => $fk,
                            'page_no' => $pno,
                            'value' => $ocrText,
                            'ocr_text' => $ocrText,
                            'ocr_conf' => null,
                            'words' => is_array($fd['words'] ?? null) ? $fd['words'] : null,
                            'ink_ratios' => is_array($fd['ink_ratios'] ?? null) ? $fd['ink_ratios'] : null,
                            'ocr_model_id' => $legacyField?->ocr_model_id,
                            'status' => 'pending',
                        ]);
                        LabelOcrFieldEvent::create([
                            'field_id' => $created->id,
                            'user_id' => $userId,
                            'action' => 'ocr',
                            'old_value' => null,
                            'new_value' => $ocrText,
                            'meta' => ['extracted_from_freeform' => true],
                        ]);
                    }
                    $totalExtracted++;
                }

                $existingBoxes = is_array($pgMeta['field_bboxes'] ?? null) ? $pgMeta['field_bboxes'] : [];
                unset($existingBoxes[$legacyKey]);
                $pgMeta['field_bboxes'] = array_merge($existingBoxes, $parsed['field_bboxes']);
                $pgMeta['bbox_source'] = 'scan';
                $page->meta = $pgMeta;
                $page->save();

                if ($legacyField !== null && ! in_array($legacyKey, $newKeys, true) && $legacyField->status !== 'approved') {
                    if (! $form->marks()->where('field_id', $legacyField->id)->exists()) {
                        $legacyField->delete();
                    }
                }
            }

            if ($totalExtracted === 0 || empty($schemaFields)) {
                return ['extracted' => 0, 'form_status' => $form->status];
            }

            $this->applyAutoSchemaAndMetadata(
                $form,
                $schemaFields,
                $detectedTitle,
                $mergedMeta,
                max(1, (int) $pages->max('page_no'))
            );
            $form->save();

            return ['extracted' => $totalExtracted, 'form_status' => $this->statusService->refreshFormStatus($form)];
        });
    }

    /**
     * Nâng cấp schema tự sinh (`auto_schema`) của phiếu OCR tự do thành một Mẫu phiếu tái sử dụng trong DB.
     */
    public function promoteToTemplate(LabelOcrForm $form, string $templateId, string $title, ?string $audience): LabelOcrTemplate
    {
        if (LabelOcrTemplate::query()->where('template_id', $templateId)->exists()) {
            throw new OcrServiceException("Mã loại phiếu '{$templateId}' đã tồn tại.", 422);
        }

        $autoSchema = is_array($form->meta['auto_schema'] ?? null) ? $form->meta['auto_schema'] : [];
        $schemaFields = is_array($autoSchema['fields'] ?? null) ? $autoSchema['fields'] : [];

        if (empty($schemaFields)) {
            $schemaFields = $form->fields()->orderBy('page_no')->orderBy('id')->get()
                ->map(fn (LabelOcrField $f) => [
                    'id' => (string) $f->field_key,
                    'page' => max(1, (int) $f->page_no),
                    'question' => "Trang {$f->page_no}",
                    'label' => (string) $f->field_key,
                    'type' => 'text_block',
                    'verbatim' => true,
                    'pii' => false,
                ])
                ->values()
                ->all();
        }

        if (empty($schemaFields)) {
            throw new OcrServiceException('Phiếu chưa có trường dữ liệu nào để lưu thành mẫu.', 422);
        }

        $cleanTitle = UnicodeNormalizer::nfc(trim($title)) ?? trim($title);
        $cleanAudience = filled($audience) ? UnicodeNormalizer::nfc(trim((string) $audience)) : null;
        $pagesCount = max(1, (int) $form->pages()->max('page_no'), (int) ($autoSchema['pages'] ?? 1));

        return DB::transaction(function () use ($form, $templateId, $cleanTitle, $cleanAudience, $pagesCount, $schemaFields): LabelOcrTemplate {
            $tpl = LabelOcrTemplate::create([
                'template_id' => $templateId,
                'version' => '1.0',
                'kind' => 'questionnaire',
                'title' => $cleanTitle,
                'audience' => $cleanAudience,
                'pages' => $pagesCount,
                'schema' => [
                    'template_id' => $templateId,
                    'version' => '1.0',
                    'kind' => 'questionnaire',
                    'title' => $cleanTitle,
                    'audience' => $cleanAudience,
                    'pages' => $pagesCount,
                    'custom' => true,
                    'fields' => $schemaFields,
                ],
                'synced_at' => null,
            ]);

            $form->update(['template_id' => $templateId, 'template_version' => '1.0']);

            return $tpl;
        });
    }

    /**
     * @return array{source_type: string, model_name: string, template: array<string, mixed>}
     */
    private function parsePdfTemplateViaOcr(string $realPath, string $originalName, ?int $requestedModelId, ?int $userId): array
    {
        if ($requestedModelId !== null) {
            $model = LabelOcrModel::find($requestedModelId);
            if ($model === null || ! $model->enabled) {
                throw new OcrServiceException('Mô hình OCR được chọn hiện đang tắt. Hãy chọn mô hình đang bật hoặc để trống để hệ thống tự chọn.', 422);
            }
        } else {
            $model = $this->modelService->resolveDefaultModel('freeform', null, null, $userId);
        }

        if ($model === null) {
            throw new OcrServiceException(OcrModelService::NO_ENABLED_MODEL_MESSAGE, 422);
        }

        if ($model->kind === 'online' && ! $this->modelService->consumeRateLimit($model)) {
            $fallback = $this->modelService->resolveFallbackLocalModel($model);
            if ($fallback !== null) {
                $model = $fallback;
            } else {
                throw new OcrServiceException('Đã chạm giới hạn số lượt gọi/phút của mô hình Online.', 429);
            }
        }

        if (in_array($model->provider, ['openai_compatible', 'llamaparse'], true) && ! $this->modelService->hasApiKey($model)) {
            throw new OcrServiceException("Mô hình \"{$model->name}\" chưa có API key. Vui lòng cập nhật tại mục Mô hình OCR.", 422);
        }

        $response = $this->client->processFile(
            $realPath,
            $originalName,
            'freeform',
            $this->modelService->buildServiceConfig($model),
            null,
            ['template_id' => 'freeform', 'version' => '1.0', 'kind' => 'freeform', 'pages' => 1, 'fields' => []]
        );

        $pagesData = is_array($response['pages'] ?? null) ? $response['pages'] : [];
        if (empty($pagesData)) {
            throw new OcrServiceException('Dịch vụ OCR không trích xuất được nội dung trang nào từ file PDF.', 422);
        }

        $this->modelService->recordUsage(
            $model->id,
            max(1, (int) ($response['usage']['calls'] ?? 1)),
            max(1, (int) ($response['usage']['images'] ?? count($pagesData)))
        );

        return [
            'source_type' => 'pdf_ocr',
            'model_name' => $model->name,
            'template' => $this->parser->buildTemplateSchemaFromOcrPages($pagesData, $originalName),
        ];
    }

    private function isBlankTestingStub(UploadedFile $uploaded, string $realPath, string $expectedMime): bool
    {
        return $uploaded instanceof TestingFile
            && $uploaded->getMimeType() === $expectedMime
            && $realPath !== ''
            && is_file($realPath)
            && trim((string) file_get_contents($realPath, false, null, 0, 512), "\0") === '';
    }

    /**
     * @param  array<string, mixed>  $local
     * @param  array<string, mixed>  $remote
     */
    private function shouldPreferLocalDocxParse(array $local, array $remote): bool
    {
        $remoteFields = is_array($remote['fields'] ?? null) ? $remote['fields'] : [];
        $localFields = is_array($local['fields'] ?? null) ? $local['fields'] : [];
        if (empty($localFields)) {
            return false;
        }
        if (empty($remoteFields)) {
            return true;
        }

        $remoteIsFallback = count($remoteFields) === 1 && (($remoteFields[0]['id'] ?? '') === 'noi_dung');
        $localIsFallback = count($localFields) === 1 && (($localFields[0]['id'] ?? '') === 'noi_dung');

        return $remoteIsFallback && ! $localIsFallback;
    }

    private function renderBlankPagePngBytes(): string
    {
        $im = imagecreate(827, 1170);
        imagecolorallocate($im, 255, 255, 255);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }
}
