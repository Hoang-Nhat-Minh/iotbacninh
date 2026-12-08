<?php

namespace App\Jobs\Ocr;

use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrFieldEvent;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrJob;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Services\Ocr\OcrDynamicFormParser;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrModelService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use App\Support\UnicodeNormalizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessOcrPage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(
        public readonly int $ocrJobId,
        public readonly int $formId,
        public readonly int $pageId,
        public readonly ?string $templateHint = null,
        public readonly ?int $modelId = null
    ) {}

    public function handle(
        OcrServiceClient $client,
        OcrFormStatusService $statusService,
        OcrModelService $modelService,
        ?OcrDynamicFormParser $dynamicParser = null
    ): void {
        $dynamicParser ??= app(OcrDynamicFormParser::class);
        $job = LabelOcrJob::find($this->ocrJobId);
        $form = LabelOcrForm::find($this->formId);
        $page = LabelOcrPage::find($this->pageId);

        if ($job === null || $form === null || $page === null) {
            return;
        }

        $job->update(['status' => 'processing', 'progress' => 15, 'error' => null]);
        $page->update(['status' => 'processing']);
        $form->update(['status' => 'processing']);

        try {
            $disk = Storage::disk('ocr');
            $absolutePath = $disk->path($page->original_path);
            if (! is_file($absolutePath)) {
                throw new OcrServiceException('Không tìm thấy tệp ảnh/PDF nguồn trên hệ thống.');
            }

            $effectiveTemplateId = $this->templateHint ?: $form->template_id;
            $templateForGuard = $effectiveTemplateId === 'freeform'
                ? null
                : $statusService->getTemplateForForm($form);
            if ($templateForGuard === null && ! in_array($effectiveTemplateId, ['auto', 'freeform'], true)) {
                $templateForGuard = LabelOcrTemplate::query()
                    ->where('template_id', $effectiveTemplateId)
                    ->orderByDesc('id')
                    ->first();
            }

            $model = $modelService->resolveDefaultModel(
                $effectiveTemplateId !== 'auto' ? $effectiveTemplateId : null,
                null,
                $this->modelId,
                $form->created_by
            );

            if ($model === null) {
                throw new OcrServiceException(OcrModelService::NO_ENABLED_MODEL_MESSAGE);
            }

            // Chặn gửi danh sách (DS5/DS6) lên mô hình online -> chuyển sang local dự phòng
            if ($model->kind === 'online' && $modelService->isFieldBlockedFromOnline($templateForGuard, '*', $effectiveTemplateId)) {
                $model = $modelService->resolveFallbackLocalModel($model) ?? $model;
            }

            if ($model->kind === 'online' && ! $modelService->consumeRateLimit($model)) {
                $fallback = $modelService->resolveFallbackLocalModel($model);
                if ($fallback !== null) {
                    $model = $fallback;
                } else {
                    throw new OcrServiceException('Đã chạm giới hạn số lượt gọi/phút của mô hình Online.');
                }
            }

            if (in_array($model->provider, ['openai_compatible', 'llamaparse'], true) && ! $modelService->hasApiKey($model)) {
                throw new OcrServiceException("Mô hình \"{$model->name}\" chưa có API key. Vui lòng cập nhật API key tại mục Mô hình OCR.");
            }

            if ($model->kind === 'online') {
                $blockPii = $modelService->isPiiBlockedOnline();
                $localFallback = $modelService->resolveFallbackLocalModel($model);
                $modelConfig = $modelService->buildServiceConfig($model, [
                    'skip_pii_online' => $blockPii,
                    'pii_field_keys' => $blockPii ? $modelService->getPiiFieldKeys($templateForGuard, $effectiveTemplateId) : [],
                    'local_fallback' => $localFallback !== null ? $modelService->buildServiceConfig($localFallback) : null,
                ]);
            } else {
                $modelConfig = $modelService->buildServiceConfig($model);
            }

            $templateSchemaPayload = null;
            if ($effectiveTemplateId === 'freeform') {
                $templateSchemaPayload = [
                    'template_id' => 'freeform',
                    'version' => '1.0',
                    'kind' => 'freeform',
                    'pages' => 1,
                    'fields' => [],
                ];
            } elseif ($templateForGuard !== null && is_array($templateForGuard->schema)) {
                $templateSchemaPayload = [
                    'template_id' => $templateForGuard->template_id,
                    'version' => $templateForGuard->version,
                    'kind' => $templateForGuard->kind,
                    'title' => $templateForGuard->title,
                    'pages' => $templateForGuard->pages,
                    'fields' => $templateForGuard->schema['fields'] ?? [],
                    'rows' => $templateForGuard->schema['rows'] ?? [],
                    'page_size_px' => $templateForGuard->schema['page_size_px'] ?? [1654, 2339],
                ];
            }

            $response = $client->processFile(
                $absolutePath,
                basename($page->original_path),
                $this->templateHint ?: ($form->template_id !== 'auto' ? $form->template_id : null),
                $modelConfig,
                $this->ocrJobId,
                $templateSchemaPayload
            );

            $pagesData = $response['pages'] ?? [];
            if (! is_array($pagesData) || empty($pagesData)) {
                throw new OcrServiceException('Dịch vụ OCR không trả về dữ liệu trang.');
            }

            if ($model !== null) {
                $usageCalls = max(1, (int) ($response['usage']['calls'] ?? 1));
                $usageImages = max(1, (int) ($response['usage']['images'] ?? count($pagesData)));
                $modelService->recordUsage($model->id, $usageCalls, $usageImages);
            }

            $activeForm = $form;
            $touchedForms = [$form->id => $form];
            $totalPages = count($pagesData);

            foreach ($pagesData as $idx => $pageData) {
                if (! is_array($pageData)) {
                    continue;
                }

                $detectedTemplateId = (string) ($pageData['template_id'] ?? $activeForm->template_id);
                if ($detectedTemplateId === '' || $detectedTemplateId === 'auto') {
                    $detectedTemplateId = 'b1';
                }
                $detectedVersion = (string) ($pageData['template_version'] ?? $activeForm->template_version ?: '1.0');
                $detectedPageNo = max(1, (int) ($pageData['page_no'] ?? ($idx === 0 ? $page->page_no : $idx + 1)));
                $codeGuess = isset($pageData['form_code_guess']) && $pageData['form_code_guess'] !== ''
                    ? UnicodeNormalizer::nfc((string) $pageData['form_code_guess'])
                    : null;

                if ($idx === 0) {
                    $activeForm->template_id = $detectedTemplateId;
                    $activeForm->template_version = $detectedVersion;
                    if ($codeGuess !== null && empty($activeForm->code)) {
                        $activeForm->code = $codeGuess;
                    }
                    $activeForm->save();
                    $targetPage = $page;
                } else {
                    $startsNewForm = ($detectedPageNo === 1 && $activeForm->pages()->count() > 0)
                        || $detectedTemplateId !== $activeForm->template_id;

                    if ($startsNewForm) {
                        $activeForm = LabelOcrForm::create([
                            'batch_id' => $form->batch_id,
                            'template_id' => $detectedTemplateId,
                            'template_version' => $detectedVersion,
                            'code' => $codeGuess,
                            'status' => 'processing',
                            'created_by' => $form->created_by,
                        ]);
                        $touchedForms[$activeForm->id] = $activeForm;
                    } elseif ($codeGuess !== null && empty($activeForm->code)) {
                        $activeForm->code = $codeGuess;
                        $activeForm->save();
                    }

                    $existingPage = ! $startsNewForm
                        ? LabelOcrPage::query()
                            ->where('form_id', $activeForm->id)
                            ->where('page_no', $detectedPageNo)
                            ->first()
                        : null;

                    if ($existingPage !== null) {
                        $existingPage->update(['status' => 'processing']);
                        $targetPage = $existingPage;
                    } else {
                        $targetPage = LabelOcrPage::create([
                            'form_id' => $activeForm->id,
                            'page_no' => $detectedPageNo,
                            'original_path' => $page->original_path,
                            'status' => 'processing',
                            'needs_assignment' => false,
                        ]);
                    }
                }

                $alignedPath = $targetPage->aligned_path;
                if (! empty($pageData['aligned_png_b64']) && is_string($pageData['aligned_png_b64'])) {
                    $binary = base64_decode($pageData['aligned_png_b64'], true);
                    if ($binary !== false && $binary !== '') {
                        $ext = str_starts_with($binary, "\xFF\xD8\xFF") ? 'jpg' : 'png';
                        $alignedPath = "aligned/{$activeForm->id}/page_{$detectedPageNo}_{$targetPage->id}.{$ext}";
                        $disk->put($alignedPath, $binary);
                    }
                    unset($binary);
                }

                $existingMeta = is_array($targetPage->meta) ? $targetPage->meta : [];
                $originalPngPath = $existingMeta['original_png_path'] ?? null;
                if (! empty($pageData['original_png_b64']) && is_string($pageData['original_png_b64'])) {
                    $origBinary = base64_decode($pageData['original_png_b64'], true);
                    if ($origBinary !== false && $origBinary !== '') {
                        $origExt = str_starts_with($origBinary, "\xFF\xD8\xFF") ? 'jpg' : 'png';
                        $originalPngPath = "originals/{$activeForm->id}/page_{$detectedPageNo}_{$targetPage->id}.{$origExt}";
                        $disk->put($originalPngPath, $origBinary);
                    }
                    unset($origBinary);
                }

                $structuredPageKeys = null;
                if ($detectedTemplateId === 'freeform') {
                    $rawPageFields = is_array($pageData['fields'] ?? null) ? $pageData['fields'] : [];
                    $isRawFreeformPage = empty($rawPageFields)
                        || (count($rawPageFields) === 1 && preg_match('/^p\d+\.noi_dung$/', (string) ($rawPageFields[0]['field_key'] ?? '')) === 1);

                    if ($isRawFreeformPage) {
                        $rawText = (string) ($pageData['page_markdown'] ?? ($rawPageFields[0]['ocr_text'] ?? ''));
                        $rawWords = is_array($rawPageFields[0]['words'] ?? null) ? $rawPageFields[0]['words'] : [];
                        $fallbackBox = is_array($rawPageFields[0]['bbox_norm'] ?? null) ? $rawPageFields[0]['bbox_norm'] : null;

                        $parsed = $dynamicParser->extractStructuredPage($rawText, $detectedPageNo, $rawWords, $fallbackBox);
                        if ($parsed['is_structured']) {
                            $pageData['fields'] = $parsed['field_values'];
                            $pageData['field_bboxes'] = $parsed['field_bboxes'];
                            $structuredPageKeys = array_values(array_filter(array_map(
                                static fn ($f) => is_array($f) ? (string) ($f['field_key'] ?? '') : '',
                                $parsed['field_values']
                            )));

                            $formMeta = is_array($activeForm->meta) ? $activeForm->meta : [];
                            $autoSchema = is_array($formMeta['auto_schema'] ?? null) ? $formMeta['auto_schema'] : [];
                            $existingSchemaFields = is_array($autoSchema['fields'] ?? null) ? $autoSchema['fields'] : [];
                            $keptOtherPages = array_values(array_filter(
                                $existingSchemaFields,
                                static fn ($sf) => is_array($sf) && (int) ($sf['page'] ?? 1) !== $detectedPageNo
                            ));
                            $mergedSchemaFields = array_merge($keptOtherPages, $parsed['schema_fields']);
                            usort($mergedSchemaFields, static fn ($a, $b) => ((int) ($a['page'] ?? 1)) <=> ((int) ($b['page'] ?? 1)));

                            $fallbackTitle = is_string($formMeta['source_filename'] ?? null) && trim($formMeta['source_filename']) !== ''
                                ? pathinfo($formMeta['source_filename'], PATHINFO_FILENAME)
                                : 'Phiếu OCR tự do';
                            $resolvedTitle = (! empty($parsed['title']) && ($detectedPageNo === 1 || empty($autoSchema['title'])))
                                ? (string) $parsed['title']
                                : (string) ($autoSchema['title'] ?? $fallbackTitle);

                            $formMeta['auto_schema'] = [
                                'template_id' => 'freeform',
                                'version' => '1.0',
                                'kind' => 'questionnaire',
                                'title' => $resolvedTitle,
                                'pages' => max((int) ($autoSchema['pages'] ?? 1), $detectedPageNo),
                                'auto_generated' => true,
                                'fields' => $mergedSchemaFields,
                            ];
                            $activeForm->meta = $formMeta;

                            if (empty($activeForm->code) && ! empty($parsed['metadata']['code'])) {
                                $activeForm->code = UnicodeNormalizer::nfc((string) $parsed['metadata']['code']);
                            }
                            if (empty($activeForm->location) && ! empty($parsed['metadata']['location'])) {
                                $activeForm->location = UnicodeNormalizer::nfc((string) $parsed['metadata']['location']);
                            }
                            if (empty($activeForm->surveyor) && ! empty($parsed['metadata']['surveyor'])) {
                                $activeForm->surveyor = UnicodeNormalizer::nfc((string) $parsed['metadata']['surveyor']);
                            }
                            $activeForm->save();
                        }
                    }
                }

                $mergedFieldBboxes = is_array($existingMeta['field_bboxes'] ?? null)
                    ? $existingMeta['field_bboxes']
                    : [];
                if ($structuredPageKeys !== null) {
                    unset($mergedFieldBboxes[sprintf('p%02d.noi_dung', $detectedPageNo)]);
                }
                if (is_array($pageData['field_bboxes'] ?? null)) {
                    foreach ($pageData['field_bboxes'] as $fk => $box) {
                        if (is_string($fk) && $fk !== '' && is_array($box) && count($box) === 4) {
                            $mergedFieldBboxes[$fk] = array_map('floatval', array_values($box));
                        }
                    }
                }
                foreach (($pageData['fields'] ?? []) as $fd) {
                    if (! is_array($fd) || empty($fd['field_key'])) {
                        continue;
                    }
                    $bn = $fd['bbox_norm'] ?? null;
                    if (is_array($bn) && count($bn) === 4) {
                        $mergedFieldBboxes[(string) $fd['field_key']] = array_map('floatval', array_values($bn));
                    }
                }

                $isRealScan = array_key_exists('is_real_scan', $pageData)
                    ? (bool) $pageData['is_real_scan']
                    : ($existingMeta['is_real_scan'] ?? null);
                $bboxSource = (! empty($mergedFieldBboxes) || $isRealScan === true)
                    ? 'scan'
                    : ($existingMeta['bbox_source'] ?? null);
                $imageSize = is_array($pageData['image_size'] ?? null) && count($pageData['image_size']) === 2
                    ? array_map('intval', array_values($pageData['image_size']))
                    : ($existingMeta['image_size'] ?? null);

                $targetPage->update([
                    'page_no' => $detectedPageNo,
                    'aligned_path' => $alignedPath,
                    'align_score' => isset($pageData['align_score']) ? (float) $pageData['align_score'] : null,
                    'status' => 'ready',
                    'needs_assignment' => (bool) ($pageData['needs_assignment'] ?? false),
                    'meta' => array_merge($existingMeta, array_filter([
                        'confidence' => $pageData['confidence'] ?? null,
                        'skew_deg' => $pageData['skew_deg'] ?? null,
                        'markdown' => $pageData['page_markdown'] ?? null,
                        'original_png_path' => $originalPngPath,
                        'field_bboxes' => ! empty($mergedFieldBboxes) ? $mergedFieldBboxes : null,
                        'bbox_source' => $bboxSource,
                        'is_real_scan' => $isRealScan,
                        'image_size' => $imageSize,
                    ], static fn ($v) => $v !== null)),
                ]);

                foreach (($pageData['fields'] ?? []) as $fieldData) {
                    if (! is_array($fieldData) || empty($fieldData['field_key'])) {
                        continue;
                    }
                    $usedModelId = isset($fieldData['used_model_id']) && is_numeric($fieldData['used_model_id'])
                        ? (int) $fieldData['used_model_id']
                        : $model?->id;
                    $fieldPageNo = isset($fieldData['page_no']) && is_numeric($fieldData['page_no'])
                        ? max(1, (int) $fieldData['page_no'])
                        : $detectedPageNo;

                    $this->persistField(
                        $activeForm,
                        $fieldPageNo,
                        $fieldData,
                        $usedModelId,
                        $job->created_by
                    );
                }

                if ($structuredPageKeys !== null) {
                    $this->pruneStaleUneditedFields($activeForm, $detectedPageNo, $structuredPageKeys);
                }

                $job->update([
                    'progress' => (int) min(95, round((($idx + 1) / $totalPages) * 90)),
                ]);
            }

            foreach ($touchedForms as $touchedForm) {
                $statusService->refreshFormStatus($touchedForm);
            }

            $job->update([
                'status' => 'completed',
                'progress' => 100,
                'error' => null,
            ]);
        } catch (Throwable $e) {
            $page->update(['status' => 'error']);
            $form->update(['status' => 'error']);
            $job->update([
                'status' => 'failed',
                'error' => mb_substr($this->sanitizeErrorMessage($e->getMessage(), $model ?? null), 0, 500),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        LabelOcrPage::query()->where('id', $this->pageId)->update(['status' => 'error']);
        LabelOcrForm::query()->where('id', $this->formId)->update(['status' => 'error']);
        $model = $this->modelId !== null ? LabelOcrModel::find($this->modelId) : null;
        LabelOcrJob::query()->where('id', $this->ocrJobId)->update([
            'status' => 'failed',
            'error' => mb_substr($this->sanitizeErrorMessage('Quá thời gian hoặc lỗi worker: ' . $e->getMessage(), $model), 0, 500),
        ]);
    }

    private function sanitizeErrorMessage(string $message, ?LabelOcrModel $model = null): string
    {
        $secrets = array_filter([
            $model?->secret,
            trim((string) config('services.ocr.llama_cloud_api_key', '')),
            trim((string) config('services.ocr.token', '')),
        ], static fn ($s) => is_string($s) && $s !== '');

        $clean = $message;
        foreach ($secrets as $sec) {
            $clean = str_replace($sec, '***', $clean);
        }

        return (string) preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer ***', $clean);
    }

    private function persistField(
        LabelOcrForm $form,
        int $pageNo,
        array $fieldData,
        ?int $modelId,
        ?int $userId
    ): void {
        $fieldKey = (string) $fieldData['field_key'];
        $ocrText = isset($fieldData['ocr_text']) ? UnicodeNormalizer::nfc((string) $fieldData['ocr_text']) : null;
        $ocrConf = isset($fieldData['ocr_conf']) ? (float) $fieldData['ocr_conf'] : null;

        $existing = LabelOcrField::query()
            ->where('form_id', $form->id)
            ->where('field_key', $fieldKey)
            ->first();

        $hasHumanEdit = $existing !== null && (
            $existing->status === 'approved'
            || $existing->events()->whereIn('action', ['edit', 'review', 'restore'])->exists()
        );

        $attributes = [
            'page_no' => $pageNo,
            'ocr_text' => $ocrText,
            'ocr_conf' => $ocrConf,
            'words' => is_array($fieldData['words'] ?? null) ? $fieldData['words'] : null,
            'ink_ratios' => is_array($fieldData['ink_ratios'] ?? null) ? $fieldData['ink_ratios'] : null,
            'ocr_model_id' => $modelId,
        ];

        if (! $hasHumanEdit) {
            $attributes['value'] = $ocrText;
            $attributes['status'] = 'pending';
        }

        if ($existing !== null) {
            $oldValue = $existing->value;
            unset($attributes['ocr_text']); // Preserve the first OCR transcription across retries.
            if (! $hasHumanEdit) {
                $attributes['value_delta'] = null;
            }
            $existing->fill($attributes);
            $existing->save();
            $field = $existing;
        } else {
            $oldValue = null;
            $field = LabelOcrField::create(array_merge([
                'form_id' => $form->id,
                'field_key' => $fieldKey,
                'value' => $ocrText,
                'status' => 'pending',
            ], $attributes));
        }

        LabelOcrFieldEvent::create([
            'field_id' => $field->id,
            'user_id' => $userId,
            'action' => 'ocr',
            'old_value' => $oldValue,
            'new_value' => $ocrText,
            'meta' => array_filter([
                'model_id' => $modelId,
                'align_score' => $fieldData['align_score'] ?? null,
            ], static fn ($v) => $v !== null),
        ]);
    }

    /**
     * Dọn các trường cũ chưa qua chỉnh sửa/duyệt trên trang khi OCR tự do chuyển sang biểu mẫu có cấu trúc
     * (ví dụ xoá `p01.noi_dung` cũ khi bấm chạy OCR lại).
     *
     * @param  array<int, string>  $keepFieldKeys
     */
    private function pruneStaleUneditedFields(LabelOcrForm $form, int $pageNo, array $keepFieldKeys): void
    {
        $staleFields = LabelOcrField::query()
            ->where('form_id', $form->id)
            ->where('page_no', $pageNo)
            ->whereNotIn('field_key', $keepFieldKeys)
            ->where('status', '!=', 'approved')
            ->get();

        foreach ($staleFields as $stale) {
            $hasHumanAction = $stale->events()->whereIn('action', ['edit', 'review', 'restore'])->exists()
                || $form->marks()->where('field_id', $stale->id)->exists();
            if (! $hasHumanAction) {
                $stale->delete();
            }
        }
    }
}
