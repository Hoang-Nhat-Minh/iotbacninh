<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrField;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrMark;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Models\Labeling\Ocr\LabelOcrTemplate;

class OcrFormStatusService
{
    public function refreshFormStatus(LabelOcrForm $form): string
    {
        $pageStatuses = LabelOcrPage::query()
            ->where('form_id', $form->id)
            ->pluck('status');

        if ($pageStatuses->contains('error')) {
            $newStatus = 'error';
        } elseif ($pageStatuses->contains('processing') || ($pageStatuses->contains('pending') && $pageStatuses->contains('ready'))) {
            $newStatus = 'processing';
        } elseif ($pageStatuses->contains('pending')) {
            $newStatus = 'pending';
        } else {
            $unresolvedRed = LabelOcrMark::query()
                ->where('form_id', $form->id)
                ->where('color', 'red')
                ->whereNull('resolved_at')
                ->exists();

            if ($unresolvedRed) {
                $newStatus = 'needs_review';
            } else {
                $totalFields = LabelOcrField::query()->where('form_id', $form->id)->count();
                $approvedFields = LabelOcrField::query()
                    ->where('form_id', $form->id)
                    ->where('status', 'approved')
                    ->count();

                $newStatus = ($totalFields > 0 && $approvedFields === $totalFields)
                    ? 'approved'
                    : 'ready';
            }
        }

        if ($form->status !== $newStatus) {
            $form->status = $newStatus;
            $form->save();
        }

        return $newStatus;
    }

    public function getTemplateForForm(LabelOcrForm $form): ?LabelOcrTemplate
    {
        return LabelOcrTemplate::query()
            ->where('template_id', $form->template_id)
            ->where('version', $form->template_version)
            ->first()
            ?? LabelOcrTemplate::query()
                ->where('template_id', $form->template_id)
                ->orderByDesc('id')
                ->first();
    }

    public function findFieldDefinition(?LabelOcrTemplate $template, string $fieldKey): ?array
    {
        if ($template === null || ! is_array($template->schema)) {
            return null;
        }

        $fields = $template->schema['fields'] ?? [];
        if (! is_array($fields)) {
            return null;
        }

        $bestMatch = null;
        $bestIdLen = -1;

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }
            $id = (string) ($field['id'] ?? '');
            if ($id === '') {
                continue;
            }
            if ($id === $fieldKey) {
                return $field;
            }
            if (str_starts_with($fieldKey, $id . '.') && strlen($id) > $bestIdLen) {
                $bestIdLen = strlen($id);
                $bestMatch = $field;
            }
        }

        return $bestMatch;
    }

    /**
     * Resolve expanded cell/row field keys (e.g. table `c20.sau_duc_cuong_qua.hoat_chat`
     * or checkbox_matrix `c28.chon_thuoc`) into concrete display/bbox descriptors.
     */
    public function resolveFieldView(?LabelOcrTemplate $template, string $fieldKey): ?array
    {
        $def = $this->findFieldDefinition($template, $fieldKey);
        if ($def === null) {
            if (preg_match('/^p(\d+)\.noi_dung$/', $fieldKey, $m)) {
                $pno = max(1, (int) $m[1]);

                return [
                    'id' => $fieldKey,
                    'page' => $pno,
                    'question' => "Trang {$pno}",
                    'label' => "Nội dung OCR tự do (Trang {$pno})",
                    'type' => 'text_block',
                    'verbatim' => true,
                    'pii' => false,
                ];
            }

            return null;
        }

        $defId = (string) ($def['id'] ?? '');
        $type = (string) ($def['type'] ?? 'text_line');

        if ($type === 'table' && $defId !== '' && str_starts_with($fieldKey, $defId . '.')) {
            $suffix = substr($fieldKey, strlen($defId) + 1);
            $parts = explode('.', $suffix, 2);
            if (count($parts) === 2) {
                [$rowKey, $colKey] = $parts;
                $matchedRow = null;
                foreach (($def['rows'] ?? []) as $row) {
                    if (is_array($row) && (($row['value'] ?? '') === $rowKey)) {
                        $matchedRow = $row;
                        break;
                    }
                }
                $matchedColIdx = null;
                $colLabel = $colKey;
                foreach (array_values($def['columns'] ?? []) as $idx => $col) {
                    $cVal = is_array($col) ? (string) ($col['value'] ?? '') : (string) $col;
                    if ($cVal === $colKey) {
                        $matchedColIdx = $idx;
                        $colLabel = is_array($col) ? (string) ($col['label'] ?? $cVal) : $cVal;
                        break;
                    }
                }
                $rowLabel = (string) ($matchedRow['label'] ?? $rowKey);
                $cellBox = ($matchedRow !== null && $matchedColIdx !== null && is_array($matchedRow['cells'][$matchedColIdx] ?? null))
                    ? $matchedRow['cells'][$matchedColIdx]
                    : ($def['bbox'] ?? null);

                return array_merge($def, [
                    'type' => 'text_line',
                    'label' => ($def['label'] ?? $defId) . " — {$rowLabel} · {$colLabel}",
                    'bbox' => $cellBox,
                    'page' => (int) ($matchedRow['page'] ?? $def['page'] ?? 1),
                    'table_id' => $defId,
                ]);
            }
        }

        if ($type === 'checkbox_matrix' && $defId !== '' && str_starts_with($fieldKey, $defId . '.')) {
            $rowKey = substr($fieldKey, strlen($defId) + 1);
            $matchedRow = null;
            foreach (($def['rows'] ?? []) as $row) {
                if (is_array($row) && (($row['value'] ?? '') === $rowKey)) {
                    $matchedRow = $row;
                    break;
                }
            }
            $options = [];
            foreach (($def['columns'] ?? []) as $col) {
                if (is_array($col)) {
                    $options[] = [
                        'value' => (string) ($col['value'] ?? ''),
                        'label' => (string) ($col['label'] ?? $col['value'] ?? ''),
                    ];
                } else {
                    $options[] = ['value' => (string) $col, 'label' => (string) $col];
                }
            }
            $rowCells = is_array($matchedRow['cells'] ?? null) ? $matchedRow['cells'] : [];
            $rowBbox = ! empty($rowCells) ? $this->unionBboxes($rowCells) : ($def['bbox'] ?? null);
            $rowLabel = (string) ($matchedRow['label'] ?? $rowKey);

            return array_merge($def, [
                'type' => 'checkbox_group',
                'options' => $options,
                'multiple' => false,
                'label' => ($def['label'] ?? $defId) . " — {$rowLabel}",
                'bbox' => $rowBbox,
                'page' => (int) ($matchedRow['page'] ?? $def['page'] ?? 1),
            ]);
        }

        return $def;
    }

    /**
     * @param  array<int, array<int, int>>  $boxes
     * @return array<int, int>|null
     */
    private function unionBboxes(array $boxes): ?array
    {
        $valid = array_filter($boxes, fn ($b) => is_array($b) && count($b) === 4);
        if (empty($valid)) {
            return null;
        }
        $x0 = min(array_map(fn ($b) => (int) $b[0], $valid));
        $y0 = min(array_map(fn ($b) => (int) $b[1], $valid));
        $x1 = max(array_map(fn ($b) => (int) $b[0] + (int) $b[2], $valid));
        $y1 = max(array_map(fn ($b) => (int) $b[1] + (int) $b[3], $valid));

        return [$x0, $y0, max(1, $x1 - $x0), max(1, $y1 - $y0)];
    }

    public function isFieldPii(?LabelOcrTemplate $template, string $fieldKey, ?string $templateId = null): bool
    {
        $tid = $template?->template_id ?? (string) $templateId;
        if ($template?->kind === 'roster' || str_starts_with(strtolower($tid), 'ds')) {
            return true;
        }

        $def = $this->findFieldDefinition($template, $fieldKey);
        if ($def !== null) {
            return (bool) ($def['pii'] ?? false);
        }

        $lower = strtolower($fieldKey);

        return str_contains($lower, 'ho_ten')
            || str_contains($lower, 'so_dien_thoai')
            || str_contains($lower, 'ky_');
    }

    public function assertReviewer(LabelOcrField $field, int $userId, bool $changesValue = false): void
    {
        if (! config('services.ocr.cross_review')) {
            return;
        }

        $lastEditor = $field->events()->whereIn('action', ['edit', 'restore'])
            ->latest('id')->value('user_id');
        abort_if($changesValue || (int) $lastEditor === $userId, 409, 'Cần một người khác duyệt trường vừa sửa.');
    }

    public function validatePostOcrField(?array $fieldDef, ?string $text): ?string
    {
        if ($text === null || trim($text) === '' || $fieldDef === null) {
            return null;
        }

        $type = (string) ($fieldDef['type'] ?? 'text_line');
        $trimmed = trim($text);

        return match ($type) {
            'number' => preg_match('/^-?\d+([.,]\d+)?$/', str_replace(' ', '', $trimmed))
                ? null
                : 'Giá trị không đúng định dạng số',
            'percent' => preg_match('/^\d{1,3}([.,]\d+)?%?$/', str_replace(' ', '', $trimmed))
                ? null
                : 'Giá trị phần trăm chưa hợp lệ',
            'money' => preg_match('/^\d{1,3}([.,\s]?\d{3})*(\s*(đ|đồng|vnđ))?$/iu', $trimmed)
                ? null
                : 'Định dạng số tiền chưa khớp',
            'phone' => preg_match('/^0\d{9}$/', preg_replace('/[\s.\-]/', '', $trimmed))
                ? null
                : 'Số điện thoại cần đủ 10 chữ số bắt đầu bằng 0',
            default => null,
        };
    }
}
