<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use Illuminate\Support\Collection;

/**
 * Dựng payload gửi `/v1/ocr` cho các trường của một trang (dùng chung cho OCR lại và dựng lại khung).
 */
class OcrReocrPayloadBuilder
{
    public function __construct(
        private readonly OcrFormStatusService $statusService,
        private readonly OcrModelService $modelService
    ) {}

    /**
     * @param  Collection<int, LabelOcrField>  $fields
     */
    public function build(
        LabelOcrForm $form,
        ?LabelOcrTemplate $template,
        ?LabelOcrPage $page,
        int $pageNo,
        Collection $fields,
        array $serviceConfig,
        ?array $regionPayload = null
    ): array {
        $pageFieldBoxes = is_array($page?->meta['field_bboxes'] ?? null) ? $page->meta['field_bboxes'] : [];

        $items = $fields->map(function (LabelOcrField $f) use ($template, $form, $regionPayload, $pageFieldBoxes): array {
            $def = $this->statusService->resolveFieldView($template, $f->field_key);
            $resolvedBbox = $def['bbox'] ?? null;
            if ($resolvedBbox === null && is_array($pageFieldBoxes[$f->field_key] ?? null) && count($pageFieldBoxes[$f->field_key]) === 4) {
                $nb = array_map('floatval', array_values($pageFieldBoxes[$f->field_key]));
                if ($nb[2] > 0 && $nb[3] > 0) {
                    $resolvedBbox = [
                        (int) round($nb[0] * 1654),
                        (int) round($nb[1] * 2339),
                        max(8, (int) round($nb[2] * 1654)),
                        max(8, (int) round($nb[3] * 2339)),
                    ];
                }
            }

            $item = [
                'field_key' => $f->field_key,
                'field_id' => $f->id,
                'bbox' => $resolvedBbox,
                'field_type' => $def['type'] ?? 'text_line',
                'question' => $def['question'] ?? null,
                'label' => $def['label'] ?? $f->field_key,
                'table_id' => $def['table_id'] ?? null,
                'prompt' => $def['prompt'] ?? ($def['label'] ?? $f->field_key),
                'verbatim' => (bool) ($def['verbatim'] ?? false),
                'pii' => $this->modelService->isFieldBlockedFromOnline($template, $f->field_key, $form->template_id),
                'options' => $def['options'] ?? null,
            ];

            if ($regionPayload !== null) {
                $item['region'] = $regionPayload['box'];
                $item['region_image_size'] = $regionPayload['image_size'];
                $item['crop_mode'] = 'manual_region';
            }

            return $item;
        })->values()->all();

        $hasStructuredFreeform = $form->template_id === 'freeform'
            && $template !== null
            && is_array($template->schema)
            && ! empty($template->schema['fields']);

        $payload = [
            'form_id' => $form->id,
            'page_no' => $pageNo,
            'template_id' => $hasStructuredFreeform ? 'freeform_structured' : $form->template_id,
            'model_config' => $serviceConfig,
            'items' => $items,
        ];
        if ($form->template_id === 'freeform' && ! $hasStructuredFreeform) {
            $payload['template_schema'] = [
                'template_id' => 'freeform',
                'kind' => 'freeform',
            ];
        } elseif ($template !== null && is_array($template->schema)) {
            $payload['template_schema'] = [
                'template_id' => $hasStructuredFreeform ? 'freeform_structured' : $template->template_id,
                'version' => $template->version,
                'kind' => $hasStructuredFreeform ? 'questionnaire' : $template->kind,
                'pages' => $template->pages,
                'fields' => $template->schema['fields'] ?? [],
                'rows' => $template->schema['rows'] ?? [],
                'page_size_px' => $template->schema['page_size_px'] ?? [1654, 2339],
            ];
        }

        return $payload;
    }
}
