<?php

namespace App\Services\Ocr;

use App\Support\UnicodeNormalizer;
use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Str;
use ZipArchive;

class OcrDynamicFormParser
{
    private const MAX_DOCX_BYTES = 20971520; // 20 MB

    private const MAX_DOCX_ENTRIES = 2500;

    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const W14_NS = 'http://schemas.microsoft.com/office/word/2010/wordml';

    /**
     * Kiểm tra tệp tải lên có đúng là gói ZIP .docx hợp lệ chứa word/document.xml (chống zip-bomb & XXE).
     */
    public function isValidDocxArchive(string $filePath): bool
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return false;
        }

        $size = @filesize($filePath);
        if ($size === false || $size <= 0 || $size > self::MAX_DOCX_BYTES) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            return false;
        }

        try {
            if ($zip->numFiles <= 0 || $zip->numFiles > self::MAX_DOCX_ENTRIES) {
                return false;
            }

            $entryIndex = $zip->locateName('word/document.xml');
            if ($entryIndex === false) {
                return false;
            }

            $stat = $zip->statIndex($entryIndex);
            if (! is_array($stat) || (int) ($stat['size'] ?? 0) <= 0 || (int) ($stat['size'] ?? 0) > self::MAX_DOCX_BYTES) {
                return false;
            }

            $stream = $zip->getStream('word/document.xml');
            if ($stream === false) {
                return false;
            }
            $head = fread($stream, 4096);
            fclose($stream);

            if (! is_string($head) || trim($head) === '') {
                return false;
            }

            $upperHead = strtoupper($head);
            if (str_contains($upperHead, '<!DOCTYPE') || str_contains($upperHead, '<!ENTITY')) {
                return false;
            }

            return true;
        } finally {
            $zip->close();
        }
    }

    /**
     * Phân tích trực tiếp file .docx (word/document.xml) thành cấu trúc mẫu phiếu chuẩn
     * (hỗ trợ cả phiếu trống có dấu chấm lẫn phiếu đã điền Nhãn: Giá trị, checkbox và bảng).
     *
     * @return array<string, mixed>
     */
    public function parseDocxFile(string $filePath, string $originalFilename = 'template.docx'): array
    {
        if (! $this->isValidDocxArchive($filePath)) {
            throw new OcrServiceException('Tệp tải lên không phải định dạng .docx hợp lệ hoặc chứa cấu trúc không an toàn.', 422);
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new OcrServiceException('Không thể mở tệp .docx.', 422);
        }

        try {
            $xmlBytes = $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }

        if (! is_string($xmlBytes) || trim($xmlBytes) === '') {
            throw new OcrServiceException('Không đọc được nội dung word/document.xml trong tệp .docx.', 422);
        }

        $prevErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xmlBytes, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (! $loaded) {
            throw new OcrServiceException('Cấu trúc XML bên trong tệp .docx không hợp lệ.', 422);
        }

        $bodyNodes = $dom->getElementsByTagNameNS(self::W_NS, 'body');
        $body = $bodyNodes->item(0);
        if (! $body instanceof DOMElement) {
            throw new OcrServiceException('Tệp .docx không có phần thân tài liệu.', 422);
        }

        $stem = pathinfo($originalFilename ?: 'template.docx', PATHINFO_FILENAME);
        $suggestedTid = $this->slugify($stem, 48, 'mau_custom');

        $title = '';
        $audience = '';
        $fields = [];
        $looseKvFields = [];
        $seenIds = [];
        $tblCounter = 0;
        $currentPage = 1;
        $hasExplicitPageBreaks = false;

        $curQno = null;
        $curQHeading = '';
        $curQDesc = '';
        $curQFieldsStart = 0;
        $curQPage = 1;

        $uniqueId = function (string $base) use (&$seenIds): string {
            return $this->makeUniqueId($base, $seenIds);
        };

        $finalizeQuestion = function () use (&$curQno, &$curQHeading, &$curQDesc, &$curQFieldsStart, &$curQPage, &$fields, $uniqueId): void {
            if ($curQno === null) {
                return;
            }
            if (count($fields) === $curQFieldsStart) {
                [$inferredType, $verbatim, $pii] = $this->inferFieldMeta($curQDesc);
                $fields[] = [
                    'id' => $uniqueId(sprintf('c%02d.tra_loi', $curQno)),
                    'page' => $curQPage,
                    'question' => $curQHeading,
                    'label' => $curQDesc !== '' ? $curQDesc : $curQHeading,
                    'type' => $inferredType === 'text_line' ? 'text_block' : $inferredType,
                    'verbatim' => $verbatim || str_contains($curQDesc, '?'),
                    'pii' => $pii,
                ];
            }
            $curQno = null;
            $curQHeading = '';
            $curQDesc = '';
        };

        $elements = $this->collectDocxBodyElements($body);

        foreach ($elements as $child) {
            $localName = $child->localName;

            if ($localName === 'p') {
                if ($this->docxNodeHasPageBreakBefore($child)) {
                    $currentPage++;
                    $hasExplicitPageBreaks = true;
                }

                $rawText = $this->extractDocxParagraphText($child);
                $hasBreakAfter = $this->docxNodeHasPageBreakAfter($child);

                if (trim($rawText) !== '') {
                    foreach (preg_split('/\R/u', $rawText) ?: [] as $rawLine) {
                        $line = trim($this->normalizeText($rawLine));
                        if ($line === '' || $this->isPureBlankLine($line)) {
                            continue;
                        }

                        $lowLine = $this->stripAccentsLower($line);

                        if ($title === '' && mb_strlen($line) >= 5 && ! $this->matchQuestionLine($line) && ! $this->extractKeyValuePairs($line)) {
                            if (! str_contains($lowLine, 'doi tuong') && ! str_contains($lowLine, 'ma phieu')) {
                                $title = mb_substr($line, 0, 200);
                                continue;
                            }
                        }

                        if ($audience === '' && (str_contains($lowLine, 'doi tuong') || (str_starts_with($line, '(') && str_contains($lowLine, 'danh cho')))) {
                            $audience = mb_substr(trim((string) preg_replace('/^[^:]+:\s*/u', '', $line), "() \t"), 0, 200);
                            continue;
                        }

                        $qMatch = $this->matchQuestionLine($line, $curQno !== null || ! empty($fields));
                        if ($qMatch !== null) {
                            $finalizeQuestion();
                            $curQno = $qMatch['num'];
                            $curQHeading = $qMatch['heading'];
                            $curQDesc = $qMatch['prompt'];
                            $curQPage = $currentPage;
                            $curQFieldsStart = count($fields);

                            // Nếu dòng câu hỏi dạng "Câu 1. Diện tích: 3 sào" hoặc "Câu 1. Họ tên: ....."
                            $inlinePair = $this->extractSingleKeyValue($curQDesc);
                            if ($inlinePair !== null && ! str_contains($curQDesc, '?')) {
                                [$ftype, $verbatim, $pii] = $this->inferFieldMeta($inlinePair['label']);
                                $fields[] = [
                                    'id' => $uniqueId(sprintf('c%02d.%s', $curQno, $this->slugify($inlinePair['label'], 32, 'tra_loi'))),
                                    'page' => $currentPage,
                                    'question' => $curQHeading,
                                    'label' => $inlinePair['label'],
                                    'type' => $ftype,
                                    'verbatim' => $verbatim,
                                    'pii' => $pii,
                                ];
                            }
                            continue;
                        }

                        // Ô checkbox (☐ / ☒ / [ ] / [x])
                        $cbItems = $this->parseCheckboxItems($line);
                        if (! empty($cbItems)) {
                            $opts = [];
                            $hasOther = false;
                            foreach ($cbItems as $ci) {
                                $lbl = $ci['label'];
                                if ($lbl === '') {
                                    continue;
                                }
                                if ($ci['is_other']) {
                                    $hasOther = true;
                                }
                                $opts[] = [
                                    'value' => $this->slugify($lbl, 32, 'opt_' . (count($opts) + 1)),
                                    'label' => $lbl,
                                ];
                            }

                            if (! empty($opts)) {
                                $lastIdx = count($fields) - 1;
                                if (
                                    $curQno !== null
                                    && count($fields) > $curQFieldsStart
                                    && str_starts_with((string) ($fields[$lastIdx]['type'] ?? ''), 'checkbox')
                                    && ($fields[$lastIdx]['_qno'] ?? null) === $curQno
                                ) {
                                    $existingVals = array_column($fields[$lastIdx]['options'] ?? [], 'value');
                                    foreach ($opts as $o) {
                                        if (! in_array($o['value'], $existingVals, true)) {
                                            $fields[$lastIdx]['options'][] = $o;
                                            $existingVals[] = $o['value'];
                                        }
                                    }
                                    if ($hasOther) {
                                        $fields[$lastIdx]['type'] = 'checkbox_other';
                                    }
                                } else {
                                    $prefix = $curQno !== null ? sprintf('c%02d', $curQno) : 'opt';
                                    $qHead = $curQno !== null ? $curQHeading : 'Lựa chọn';
                                    $fields[] = [
                                        'id' => $uniqueId("{$prefix}.lua_chon"),
                                        'page' => $currentPage,
                                        'question' => $qHead,
                                        'label' => $curQDesc !== '' ? $curQDesc : $qHead,
                                        'type' => $hasOther ? 'checkbox_other' : 'checkbox_group',
                                        'multiple' => true,
                                        'options' => $opts,
                                        'verbatim' => false,
                                        'pii' => false,
                                        '_qno' => $curQno,
                                    ];
                                }
                                continue;
                            }
                        }

                        // Nhãn: Giá trị hoặc - Nhãn: ..... (hỗ trợ nhiều cặp trên cùng dòng)
                        $kvPairs = $this->extractKeyValuePairs($line);
                        if (! empty($kvPairs)) {
                            foreach ($kvPairs as $pair) {
                                $subLabel = $pair['label'];
                                [$ftype, $verbatim, $pii] = $this->inferFieldMeta($subLabel);
                                if ($curQno !== null) {
                                    $fields[] = [
                                        'id' => $uniqueId(sprintf('c%02d.%s', $curQno, $this->slugify($subLabel, 32, 'muc'))),
                                        'page' => $currentPage,
                                        'question' => $curQHeading,
                                        'label' => $subLabel,
                                        'type' => $ftype,
                                        'verbatim' => $verbatim,
                                        'pii' => $pii,
                                    ];
                                } else {
                                    $looseKvFields[] = [
                                        'id' => $uniqueId($this->slugify($subLabel, 40, 'truong')),
                                        'page' => $currentPage,
                                        'question' => '',
                                        'label' => $subLabel,
                                        'type' => $ftype,
                                        'verbatim' => $verbatim,
                                        'pii' => $pii,
                                    ];
                                }
                            }
                            continue;
                        }

                        if ($curQno !== null && $curQDesc === '') {
                            $curQDesc = $line;
                        }
                    }
                }

                if ($hasBreakAfter) {
                    $currentPage++;
                    $hasExplicitPageBreaks = true;
                }
            } elseif ($localName === 'tbl') {
                $matrix = $this->extractDocxTableMatrix($child);
                if (count($matrix) < 2 || max(array_map('count', $matrix)) < 2) {
                    continue;
                }

                $colCount = max(array_map('count', $matrix));
                if ($this->isTwoColumnKeyValueTable($matrix, $colCount)) {
                    foreach ($matrix as $rIdx => $row) {
                        $cell0 = trim((string) ($row[0] ?? ''));
                        if ($cell0 === '' || ($rIdx === 0 && $this->looksLikeKeyValueTableHeader($cell0, trim((string) ($row[1] ?? ''))))) {
                            continue;
                        }
                        $cleanLbl = rtrim($cell0, ": \t");
                        if ($cleanLbl === '' || mb_strlen($cleanLbl) > 100) {
                            continue;
                        }
                        [$ftype, $verbatim, $pii] = $this->inferFieldMeta($cleanLbl);
                        $target = [
                            'id' => $uniqueId($curQno !== null
                                ? sprintf('c%02d.%s', $curQno, $this->slugify($cleanLbl, 32, 'muc'))
                                : $this->slugify($cleanLbl, 40, 'truong')),
                            'page' => $currentPage,
                            'question' => $curQno !== null ? $curQHeading : '',
                            'label' => $cleanLbl,
                            'type' => $ftype,
                            'verbatim' => $verbatim,
                            'pii' => $pii,
                        ];
                        if ($curQno !== null) {
                            $fields[] = $target;
                        } else {
                            $looseKvFields[] = $target;
                        }
                    }
                    continue;
                }

                $tblCounter++;
                $headers = $matrix[0];
                $firstHeader = trim((string) ($headers[0] ?? ''));
                $firstColIsStt = $this->isIndexHeader($firstHeader);

                $cols = [];
                $colUsed = [];
                foreach (array_slice($headers, 1) as $ci => $hText) {
                    $hClean = trim((string) $hText) ?: ('Cột ' . ($ci + 1));
                    $cSlug = $this->makeUniqueId($this->slugify($hClean, 24, 'cot_' . ($ci + 1)), $colUsed);
                    $cols[] = ['value' => $cSlug, 'label' => $hClean];
                }

                $trows = [];
                $rowUsed = [];
                foreach (array_slice($matrix, 1) as $ri => $row) {
                    $rawFirst = trim((string) ($row[0] ?? ''));
                    $rLabel = $firstColIsStt
                        ? ('Dòng ' . ($rawFirst !== '' ? $rawFirst : ($ri + 1)))
                        : ($rawFirst !== '' ? $rawFirst : ('Dòng ' . ($ri + 1)));
                    $rSlug = $this->makeUniqueId($this->slugify($rLabel, 24, 'dong_' . ($ri + 1)), $rowUsed);
                    $trows[] = ['value' => $rSlug, 'label' => $rLabel, 'page' => $currentPage];
                }

                if (! empty($cols) && ! empty($trows)) {
                    $prefix = $curQno !== null ? sprintf('c%02d.bang', $curQno) : "bang_{$tblCounter}";
                    $fields[] = [
                        'id' => $uniqueId($prefix),
                        'page' => $currentPage,
                        'question' => $curQno !== null ? $curQHeading : "Bảng {$tblCounter}",
                        'label' => $curQDesc !== '' ? $curQDesc : ($firstHeader !== '' && ! $firstColIsStt ? $firstHeader : "Bảng {$tblCounter}"),
                        'type' => 'table',
                        'columns' => $cols,
                        'rows' => $trows,
                        'verbatim' => false,
                        'pii' => false,
                    ];
                }
            }
        }

        $finalizeQuestion();

        if (! empty($looseKvFields)) {
            $fields = array_merge($looseKvFields, $fields);
        }

        if (empty($fields)) {
            $fields = [[
                'id' => 'noi_dung',
                'page' => 1,
                'question' => 'Nội dung',
                'label' => 'Nội dung phiếu',
                'type' => 'text_block',
                'verbatim' => true,
                'pii' => false,
            ]];
        }

        if ($hasExplicitPageBreaks) {
            $totalPages = max(1, min(50, $currentPage));
            foreach ($fields as &$f) {
                unset($f['_qno']);
                $f['page'] = max(1, min($totalPages, (int) ($f['page'] ?? 1)));
            }
            unset($f);
        } else {
            $totalPages = max(1, min(30, (int) ceil(count($fields) / 8)));
            foreach ($fields as $idx => &$f) {
                unset($f['_qno']);
                $pno = min($totalPages, intdiv($idx, 8) + 1);
                $f['page'] = $pno;
                if (($f['type'] ?? '') === 'table' && is_array($f['rows'] ?? null)) {
                    foreach ($f['rows'] as &$r) {
                        if (is_array($r)) {
                            $r['page'] = $pno;
                        }
                    }
                    unset($r);
                }
            }
            unset($f);
        }

        return [
            'template_id' => $suggestedTid,
            'version' => '1.0',
            'kind' => 'questionnaire',
            'title' => $title !== '' ? $title : $stem,
            'audience' => $audience,
            'pages' => $totalPages,
            'fields' => $fields,
        ];
    }

    /**
     * Phân tích văn bản/Markdown OCR tự do của 1 trang thành biểu mẫu có cấu trúc
     * (trường thông tin, câu hỏi, checkbox đã tích, bảng biểu, tọa độ từng trường và word grounding).
     *
     * @param  array<int, array<string, mixed>>  $pageWords
     * @param  array<int, float>|null  $fallbackBboxNorm
     * @return array{
     *     is_structured: bool,
     *     title: ?string,
     *     metadata: array{code: ?string, location: ?string, surveyor: ?string},
     *     schema_fields: array<int, array<string, mixed>>,
     *     field_values: array<int, array<string, mixed>>,
     *     field_bboxes: array<string, array<int, float>>
     * }
     */
    public function extractStructuredPage(
        string $rawMarkdown,
        int $pageNo,
        array $pageWords = [],
        ?array $fallbackBboxNorm = null
    ): array {
        $normalized = str_replace(["\r\n", "\r"], "\n", $this->normalizeText($rawMarkdown));
        $fallbackBox = $this->sanitizeNormBox($fallbackBboxNorm) ?? [0.04, 0.04, 0.92, 0.92];
        $pagePrefix = sprintf('p%02d', max(1, $pageNo));

        if (trim($normalized) === '') {
            return [
                'is_structured' => false,
                'title' => null,
                'metadata' => ['code' => null, 'location' => null, 'surveyor' => null],
                'schema_fields' => [],
                'field_values' => [[
                    'field_key' => "{$pagePrefix}.noi_dung",
                    'page_no' => $pageNo,
                    'type' => 'text_block',
                    'ocr_text' => '',
                    'ocr_conf' => null,
                    'bbox_norm' => $fallbackBox,
                    'words' => [],
                ]],
                'field_bboxes' => ["{$pagePrefix}.noi_dung" => $fallbackBox],
            ];
        }

        $lines = explode("\n", $normalized);
        $totalLines = max(1, count($lines));
        $wordsByLine = $this->indexWordsByLine($normalized, $lines, $pageWords);

        $schemaFields = [];
        $fieldValues = [];
        $fieldBboxes = [];
        $seenIds = [];
        $detectedTitle = null;
        $metadata = ['code' => null, 'location' => null, 'surveyor' => null];
        $structuredHit = false;

        $uniqueId = function (string $base) use (&$seenIds): string {
            return $this->makeUniqueId($base, $seenIds, 108);
        };

        $emitField = function (
            array $schemaDef,
            string $valueText,
            int $startLine,
            int $endLine,
            ?array $inkRatios = null
        ) use (
            &$schemaFields,
            &$fieldValues,
            &$fieldBboxes,
            &$metadata,
            $wordsByLine,
            $totalLines,
            $fallbackBox,
            $pageNo
        ): void {
            $fid = (string) $schemaDef['id'];
            $cleanValue = $this->normalizeText(trim($valueText));
            $bboxNorm = $this->resolveFieldBboxNorm($startLine, $endLine, $wordsByLine, $totalLines, $fallbackBox);
            $fieldWords = in_array($schemaDef['type'] ?? '', ['checkbox_group', 'checkbox_other', 'signature'], true)
                ? []
                : $this->sliceFieldWords($cleanValue, $startLine, $endLine, $wordsByLine);

            $schemaFields[] = $schemaDef;
            $entry = [
                'field_key' => $fid,
                'page_no' => $pageNo,
                'type' => (string) ($schemaDef['type'] ?? 'text_line'),
                'ocr_text' => $cleanValue,
                'ocr_conf' => null,
                'bbox_norm' => $bboxNorm,
                'words' => $fieldWords,
            ];
            if ($inkRatios !== null) {
                $entry['ink_ratios'] = $inkRatios;
            }
            $fieldValues[] = $entry;
            $fieldBboxes[$fid] = $bboxNorm;

            $this->captureMetadataHint($metadata, (string) ($schemaDef['label'] ?? ''), (string) ($schemaDef['type'] ?? ''), $cleanValue);
        };

        $curSection = '';
        $curQ = null; // ['num' => int, 'heading' => string, 'prompt' => string, 'start' => int, 'end' => int, 'answer_lines' => array, 'has_children' => bool]
        $pendingProse = null; // ['label' => string, 'lines' => array, 'start' => int, 'end' => int, 'from_heading' => bool]
        $tblCounter = 0;

        $flushProse = function () use (&$pendingProse, $emitField, $uniqueId, $pagePrefix, $pageNo): void {
            if ($pendingProse === null) {
                return;
            }
            $text = trim(implode("\n", array_filter(array_map('trim', $pendingProse['lines']), static fn ($s) => $s !== '')));
            if ($text !== '') {
                $lbl = $pendingProse['label'] !== '' ? $pendingProse['label'] : "Nội dung trang {$pageNo}";
                $slug = $this->slugify($lbl, 36, 'noi_dung');
                $fid = $uniqueId("{$pagePrefix}.{$slug}");
                $emitField([
                    'id' => $fid,
                    'page' => $pageNo,
                    'question' => $pendingProse['from_heading'] ? $lbl : "Trang {$pageNo}",
                    'label' => $lbl,
                    'type' => mb_strlen($text) > 120 || str_contains($text, "\n") ? 'text_block' : 'text_line',
                    'verbatim' => true,
                    'pii' => false,
                ], $text, $pendingProse['start'], $pendingProse['end']);
            }
            $pendingProse = null;
        };

        $flushQuestion = function () use (&$curQ, $emitField, $uniqueId, $pagePrefix, $pageNo): void {
            if ($curQ === null) {
                return;
            }
            $answer = trim(implode("\n", array_filter(array_map('trim', $curQ['answer_lines']), static fn ($s) => $s !== '')));
            if (! $curQ['has_children'] || $answer !== '') {
                [$inferredType, $verbatim, $pii] = $this->inferFieldMeta($curQ['prompt']);
                $isLong = str_contains($answer, "\n") || mb_strlen($answer) > 110 || ($answer === '' && str_contains($curQ['prompt'], '?'));
                $type = $inferredType === 'text_line' ? ($isLong ? 'text_block' : 'text_line') : $inferredType;
                $fid = $uniqueId(sprintf('%s.c%02d.tra_loi', $pagePrefix, $curQ['num']));
                $emitField([
                    'id' => $fid,
                    'page' => $pageNo,
                    'question' => $curQ['heading'],
                    'label' => $curQ['prompt'] !== '' ? $curQ['prompt'] : $curQ['heading'],
                    'type' => $type,
                    'verbatim' => $verbatim || $type === 'text_block',
                    'pii' => $pii,
                ], $answer, $curQ['start'], $curQ['end']);
            }
            $curQ = null;
        };

        $i = 0;
        while ($i < $totalLines) {
            $rawLine = $lines[$i];
            $trimmed = trim($rawLine);

            if ($trimmed === '' || $this->isMarkdownHorizontalRule($trimmed) || $this->isPureBlankLine($trimmed)) {
                if ($pendingProse !== null && ! empty($pendingProse['lines']) && ! $pendingProse['from_heading']) {
                    // Đánh dấu tách đoạn khi gặp dòng trống giữa nhiều đoạn độc lập
                    $pendingProse['had_gap'] = true;
                }
                $i++;
                continue;
            }

            // 1A. HTML <table>...</table>
            if (preg_match('/<table\b/i', $trimmed)) {
                $flushProse();
                $tblStart = $i;
                $htmlBuf = $rawLine;
                while ($i + 1 < $totalLines && ! preg_match('/<\/table>/i', $htmlBuf)) {
                    $i++;
                    $htmlBuf .= "\n" . $lines[$i];
                }
                $tblEnd = $i;
                $matrix = $this->parseHtmlTableMatrix($htmlBuf);
                if (count($matrix) >= 2 && max(array_map('count', $matrix)) >= 2) {
                    $structuredHit = true;
                    $tblCounter++;
                    $this->emitTableBlock(
                        $matrix,
                        $tblStart,
                        $tblEnd,
                        $tblCounter,
                        $pageNo,
                        $pagePrefix,
                        $curQ,
                        $curSection,
                        $schemaFields,
                        $fieldValues,
                        $fieldBboxes,
                        $seenIds,
                        $metadata,
                        $wordsByLine,
                        $totalLines,
                        $fallbackBox
                    );
                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                    }
                }
                $i++;
                continue;
            }

            // 1B. Markdown Pipe Table (| a | b | + |---|---|)
            if ($this->isMarkdownTableStart($lines, $i)) {
                $flushProse();
                $tblStart = $i;
                $tableLineIndices = [];
                $matrix = [];
                $j = $i;
                while ($j < $totalLines && $this->looksLikeMarkdownTableRow(trim($lines[$j]))) {
                    $rowTrim = trim($lines[$j]);
                    if (! $this->isMarkdownTableSeparator($rowTrim)) {
                        $matrix[] = $this->splitMarkdownTableRow($rowTrim);
                        $tableLineIndices[] = $j;
                    }
                    $j++;
                }
                $tblEnd = max($tblStart, $j - 1);
                if (count($matrix) >= 2 && max(array_map('count', $matrix)) >= 2) {
                    $structuredHit = true;
                    $tblCounter++;
                    $this->emitTableBlock(
                        $matrix,
                        $tblStart,
                        $tblEnd,
                        $tblCounter,
                        $pageNo,
                        $pagePrefix,
                        $curQ,
                        $curSection,
                        $schemaFields,
                        $fieldValues,
                        $fieldBboxes,
                        $seenIds,
                        $metadata,
                        $wordsByLine,
                        $totalLines,
                        $fallbackBox,
                        $tableLineIndices
                    );
                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                    }
                }
                $i = $j;
                continue;
            }

            // 2. Checkbox block (1 hoặc nhiều dòng liên tiếp chứa ☐/☑/☒/[ ]/[x])
            $firstCb = $this->parseCheckboxItems($trimmed);
            if (! empty($firstCb)) {
                $flushProse();
                $structuredHit = true;
                $cbStart = $i;
                $cbEnd = $i;
                $allItems = $firstCb;
                $j = $i + 1;
                while ($j < $totalLines) {
                    $nextTrim = trim($lines[$j]);
                    if ($nextTrim === '') {
                        break;
                    }
                    $more = $this->parseCheckboxItems($nextTrim);
                    if (empty($more)) {
                        break;
                    }
                    $allItems = array_merge($allItems, $more);
                    $cbEnd = $j;
                    $j++;
                }

                $opts = [];
                $optUsed = [];
                $checkedVals = [];
                $inkRatios = [];
                $hasOther = false;
                $otherText = '';
                foreach ($allItems as $ci) {
                    $lbl = $ci['label'];
                    if ($lbl === '') {
                        continue;
                    }
                    $val = $this->makeUniqueId($this->slugify($lbl, 32, 'opt_' . (count($opts) + 1)), $optUsed);
                    $opts[] = ['value' => $val, 'label' => $lbl];
                    $inkRatios[$val] = $ci['checked'] ? 0.35 : 0.02;
                    if ($ci['checked']) {
                        $checkedVals[] = $val;
                    }
                    if ($ci['is_other']) {
                        $hasOther = true;
                        if ($ci['other_value'] !== '') {
                            $otherText = $ci['other_value'];
                        }
                    }
                }

                if (! empty($opts)) {
                    $qHead = $curQ !== null ? $curQ['heading'] : ($curSection !== '' ? $curSection : 'Lựa chọn');
                    $qLabel = $curQ !== null && $curQ['prompt'] !== '' ? $curQ['prompt'] : $qHead;
                    $cbPrefix = $curQ !== null ? sprintf('%s.c%02d', $pagePrefix, $curQ['num']) : $pagePrefix;
                    $cbId = $uniqueId("{$cbPrefix}.lua_chon");

                    $schemaDef = [
                        'id' => $cbId,
                        'page' => $pageNo,
                        'question' => $qHead,
                        'label' => $qLabel,
                        'type' => $hasOther ? 'checkbox_other' : 'checkbox_group',
                        'multiple' => true,
                        'options' => $opts,
                        'verbatim' => false,
                        'pii' => false,
                    ];

                    if ($hasOther && $otherText !== '') {
                        $otherFieldId = $uniqueId("{$cbPrefix}.khac");
                        $schemaDef['other_field'] = $otherFieldId;
                    }

                    $emitField($schemaDef, implode(', ', $checkedVals), $cbStart, $cbEnd, $inkRatios);

                    if ($hasOther && $otherText !== '' && isset($schemaDef['other_field'])) {
                        $emitField([
                            'id' => $schemaDef['other_field'],
                            'page' => $pageNo,
                            'question' => $qHead,
                            'label' => 'Khác (ghi rõ)',
                            'type' => 'text_line',
                            'verbatim' => false,
                            'pii' => false,
                        ], $otherText, $cbStart, $cbEnd);
                    }

                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                    }
                }

                $i = $j;
                continue;
            }

            // 3. Markdown Heading (# ... / ## ...) hoặc tiêu đề đầu trang viết hoa toàn bộ
            $isMdHeading = (bool) preg_match('/^(#{1,6})\s+(.+)$/u', $trimmed, $hMatch);
            $cleanLine = $this->cleanMarkdownText($trimmed);
            if ($cleanLine === '' || $this->isPureBlankLine($cleanLine)) {
                $i++;
                continue;
            }

            // Kiểm tra xem dòng heading có phải là "Câu N" không (vd: "### Câu 1. Diện tích: 3 sào")
            $qMatch = $this->matchQuestionLine($cleanLine, $curQ !== null || ! empty($schemaFields));
            if ($qMatch !== null) {
                $flushProse();
                $flushQuestion();
                $structuredHit = true;

                $promptClean = $qMatch['prompt'];
                $inlinePair = $this->extractSingleKeyValue($promptClean);
                $nextHasSub = $this->hasSubItemsNext($lines, $i + 1);
                // Nếu là "**Câu 1. Diện tích trồng:** 3,5 sào" (có sẵn giá trị sau dấu :) hoặc không có mục con phía sau -> tách trường ngay
                if ($inlinePair !== null && ($inlinePair['value'] !== '' || ! $nextHasSub)) {
                    [$ftype, $verbatim, $pii] = $this->inferFieldMeta($inlinePair['label']);
                    $val = $inlinePair['value'];
                    $endLine = $i;
                    // Gom các dòng trả lời tiếp theo nếu câu trả lời tràn xuống dòng dưới
                    $extraLines = [];
                    $j = $i + 1;
                    while ($j < $totalLines) {
                        $nextRaw = trim($lines[$j]);
                        if ($nextRaw === '' || $this->startsNewBlock($lines, $j)) {
                            break;
                        }
                        $nextClean = $this->cleanMarkdownText($nextRaw);
                        if ($nextClean !== '' && ! $this->isPureBlankLine($nextClean)) {
                            $extraLines[] = $nextClean;
                            $endLine = $j;
                        }
                        $j++;
                    }
                    if (! empty($extraLines)) {
                        $val = trim(($val !== '' ? $val . "\n" : '') . implode("\n", $extraLines));
                        if ($ftype === 'text_line') {
                            $ftype = 'text_block';
                        }
                    }

                    $fid = $uniqueId(sprintf('%s.c%02d.%s', $pagePrefix, $qMatch['num'], $this->slugify($inlinePair['label'], 30, 'tra_loi')));
                    $emitField([
                        'id' => $fid,
                        'page' => $pageNo,
                        'question' => $qMatch['heading'],
                        'label' => $inlinePair['label'],
                        'type' => $ftype,
                        'verbatim' => $verbatim || $ftype === 'text_block',
                        'pii' => $pii,
                    ], $val, $i, $endLine);

                    if ($nextHasSub) {
                        $curQ = [
                            'num' => $qMatch['num'],
                            'heading' => $qMatch['heading'],
                            'prompt' => $inlinePair['label'],
                            'start' => $i,
                            'end' => $endLine,
                            'answer_lines' => [],
                            'has_children' => true,
                        ];
                    }
                    $i = $j;
                    continue;
                }

                $curQ = [
                    'num' => $qMatch['num'],
                    'heading' => $qMatch['heading'],
                    'prompt' => $inlinePair !== null ? $inlinePair['label'] : $promptClean,
                    'start' => $i,
                    'end' => $i,
                    'answer_lines' => [],
                    'has_children' => false,
                ];
                $i++;
                continue;
            }

            // Nếu là Markdown Heading (# Tiêu đề / ## Phần II)
            if ($isMdHeading) {
                $flushProse();
                $flushQuestion();
                $structuredHit = true;
                $headingText = $this->cleanMarkdownText((string) $hMatch[2]);
                if ($headingText !== '') {
                    if ($detectedTitle === null && $pageNo === 1 && strlen($hMatch[1]) <= 2 && empty($schemaFields)) {
                        $detectedTitle = mb_substr($headingText, 0, 200);
                    }
                    $curSection = $headingText;
                    $pendingProse = [
                        'label' => $headingText,
                        'lines' => [],
                        'start' => $i,
                        'end' => $i,
                        'from_heading' => true,
                    ];
                }
                $i++;
                continue;
            }

            // Tiêu đề in hoa đầu trang 1 (VD: "PHIẾU KHẢO SÁT HỘ TRỒNG VẢI")
            if (
                $detectedTitle === null
                && $pageNo === 1
                && empty($schemaFields)
                && $curQ === null
                && $this->looksLikeUppercaseTitle($cleanLine)
                && empty($this->extractKeyValuePairs($cleanLine))
            ) {
                $detectedTitle = mb_substr($cleanLine, 0, 200);
                $curSection = $detectedTitle;
                $structuredHit = true;
                $i++;
                continue;
            }

            // 4. Dòng Key-Value ("Họ và tên: Trần Thị B", "- Diện tích: 3 sào", "Họ tên: A    SĐT: 091...")
            $kvPairs = $this->extractKeyValuePairs($cleanLine);
            if (! empty($kvPairs)) {
                $flushProse();
                $structuredHit = true;

                foreach ($kvPairs as $pair) {
                    $lbl = $pair['label'];
                    $val = $pair['value'];
                    [$ftype, $verbatim, $pii] = $this->inferFieldMeta($lbl);
                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                        $fid = $uniqueId(sprintf('%s.c%02d.%s', $pagePrefix, $curQ['num'], $this->slugify($lbl, 30, 'muc')));
                        $qHead = $curQ['heading'];
                    } else {
                        $fid = $uniqueId(sprintf('%s.%s', $pagePrefix, $this->slugify($lbl, 38, 'truong')));
                        $qHead = $curSection !== '' && $curSection !== $detectedTitle ? $curSection : '';
                    }

                    $emitField([
                        'id' => $fid,
                        'page' => $pageNo,
                        'question' => $qHead,
                        'label' => $lbl,
                        'type' => $ftype,
                        'verbatim' => $verbatim,
                        'pii' => $pii,
                    ], $val, $i, $i);
                }

                $i++;
                continue;
            }

            // 5. Dòng văn bản thường: gắn vào câu hỏi hiện tại hoặc đoạn văn theo mục
            if ($curQ !== null) {
                $curQ['answer_lines'][] = $cleanLine;
                $curQ['end'] = $i;
                $i++;
                continue;
            }

            if ($pendingProse !== null) {
                if (! empty($pendingProse['had_gap']) && ! $pendingProse['from_heading']) {
                    // Nhiều đoạn văn độc lập -> tách thành các mục rõ ràng thay vì 1 khối dài
                    $structuredHit = true;
                    $flushProse();
                    $pendingProse = [
                        'label' => 'Đoạn ' . (count($schemaFields) + 1),
                        'lines' => [$cleanLine],
                        'start' => $i,
                        'end' => $i,
                        'from_heading' => false,
                    ];
                } else {
                    $pendingProse['lines'][] = $cleanLine;
                    $pendingProse['end'] = $i;
                }
            } else {
                $pendingProse = [
                    'label' => $curSection !== '' ? $curSection : '',
                    'lines' => [$cleanLine],
                    'start' => $i,
                    'end' => $i,
                    'from_heading' => false,
                ];
            }

            $i++;
        }

        $flushQuestion();
        $flushProse();

        // Fallback tương thích ngược: nếu cả trang chỉ là 1 khối văn bản thuần không có tiêu đề/câu hỏi/key-value/checkbox/bảng
        if (! $structuredHit && count($fieldValues) <= 1) {
            $plainText = trim($this->cleanMarkdownText($normalized));
            $fallbackKey = "{$pagePrefix}.noi_dung";
            $bboxNorm = $this->resolveFieldBboxNorm(0, $totalLines - 1, $wordsByLine, $totalLines, $fallbackBox);
            $slicedWords = $this->sliceFieldWords($plainText, 0, $totalLines - 1, $wordsByLine);

            return [
                'is_structured' => false,
                'title' => $detectedTitle,
                'metadata' => $metadata,
                'schema_fields' => [],
                'field_values' => [[
                    'field_key' => $fallbackKey,
                    'page_no' => $pageNo,
                    'type' => 'text_block',
                    'ocr_text' => $plainText,
                    'ocr_conf' => null,
                    'bbox_norm' => $bboxNorm,
                    'words' => $slicedWords,
                ]],
                'field_bboxes' => [$fallbackKey => $bboxNorm],
            ];
        }

        // Trường hợp trang chỉ có duy nhất 1 dòng tiêu đề in hoa/heading mà không có thân bài
        if (empty($fieldValues) && $detectedTitle !== null) {
            $fid = $uniqueId("{$pagePrefix}.tieu_de");
            $emitField([
                'id' => $fid,
                'page' => $pageNo,
                'question' => "Trang {$pageNo}",
                'label' => 'Tiêu đề tài liệu',
                'type' => 'text_line',
                'verbatim' => true,
                'pii' => false,
            ], $detectedTitle, 0, $totalLines - 1);
        }

        return [
            'is_structured' => ! empty($schemaFields),
            'title' => $detectedTitle,
            'metadata' => $metadata,
            'schema_fields' => $schemaFields,
            'field_values' => $fieldValues,
            'field_bboxes' => $fieldBboxes,
        ];
    }

    /**
     * @param  array<int, array<int, string>>  $matrix
     * @param  array<string, mixed>|null  $curQ
     * @param  array<int, array<string, mixed>>  $schemaFields
     * @param  array<int, array<string, mixed>>  $fieldValues
     * @param  array<string, array<int, float>>  $fieldBboxes
     * @param  array<string, bool>  $seenIds
     * @param  array{code: ?string, location: ?string, surveyor: ?string}  $metadata
     * @param  array<int, array<int, array<string, mixed>>>  $wordsByLine
     * @param  array<int, float>  $fallbackBox
     * @param  array<int, int>|null  $rowLineIndices
     */
    private function emitTableBlock(
        array $matrix,
        int $tblStart,
        int $tblEnd,
        int $tblCounter,
        int $pageNo,
        string $pagePrefix,
        ?array $curQ,
        string $curSection,
        array &$schemaFields,
        array &$fieldValues,
        array &$fieldBboxes,
        array &$seenIds,
        array &$metadata,
        array $wordsByLine,
        int $totalLines,
        array $fallbackBox,
        ?array $rowLineIndices = null
    ): void {
        $colCount = max(array_map('count', $matrix));

        // Bảng 2 cột dạng [Nhãn | Giá trị] -> sinh thẳng các trường key-value gọn gàng
        if ($this->isTwoColumnKeyValueTable($matrix, $colCount)) {
            foreach ($matrix as $rIdx => $row) {
                $lbl = trim($this->cleanMarkdownText((string) ($row[0] ?? '')), ": \t");
                $val = $this->cleanBlankPlaceholder($this->cleanMarkdownText((string) ($row[1] ?? '')));
                if ($lbl === '' || ($rIdx === 0 && $this->looksLikeKeyValueTableHeader($lbl, $val))) {
                    continue;
                }
                [$ftype, $verbatim, $pii] = $this->inferFieldMeta($lbl);
                $lineIdx = $rowLineIndices[$rIdx] ?? min($tblEnd, $tblStart + $rIdx);
                $fid = $this->makeUniqueId(
                    $curQ !== null
                        ? sprintf('%s.c%02d.%s', $pagePrefix, $curQ['num'], $this->slugify($lbl, 30, 'muc'))
                        : sprintf('%s.%s', $pagePrefix, $this->slugify($lbl, 38, 'truong')),
                    $seenIds,
                    108
                );
                $bbox = $this->resolveFieldBboxNorm($lineIdx, $lineIdx, $wordsByLine, $totalLines, $fallbackBox);
                $words = $this->sliceFieldWords($val, $lineIdx, $lineIdx, $wordsByLine);

                $schemaFields[] = [
                    'id' => $fid,
                    'page' => $pageNo,
                    'question' => $curQ !== null ? $curQ['heading'] : ($curSection !== '' ? $curSection : ''),
                    'label' => $lbl,
                    'type' => $ftype,
                    'verbatim' => $verbatim,
                    'pii' => $pii,
                ];
                $fieldValues[] = [
                    'field_key' => $fid,
                    'page_no' => $pageNo,
                    'type' => $ftype,
                    'ocr_text' => $val,
                    'ocr_conf' => null,
                    'bbox_norm' => $bbox,
                    'words' => $words,
                ];
                $fieldBboxes[$fid] = $bbox;
                $this->captureMetadataHint($metadata, $lbl, $ftype, $val);
            }

            return;
        }

        $headers = array_map(fn ($h) => trim($this->cleanMarkdownText((string) $h)), $matrix[0]);
        $firstHeader = $headers[0] ?? '';
        $firstColIsStt = $this->isIndexHeader($firstHeader);

        $cols = [];
        $colUsed = [];
        for ($c = 1; $c < $colCount; $c++) {
            $hLabel = trim((string) ($headers[$c] ?? '')) ?: ('Cột ' . $c);
            $cSlug = $this->makeUniqueId($this->slugify($hLabel, 24, 'cot_' . $c), $colUsed, 28);
            $cols[] = ['value' => $cSlug, 'label' => $hLabel, 'col_index' => $c];
        }

        if (empty($cols)) {
            return;
        }

        $tableBase = $curQ !== null
            ? sprintf('%s.c%02d.bang_%02d', $pagePrefix, $curQ['num'], $tblCounter)
            : sprintf('%s.bang_%02d', $pagePrefix, $tblCounter);
        $tableId = $this->makeUniqueId($tableBase, $seenIds, 42);

        $rowsDef = [];
        $rowUsed = [];
        $dataRows = array_slice($matrix, 1);

        foreach ($dataRows as $rOffset => $row) {
            $rNum = $rOffset + 1;
            $rawFirst = trim($this->cleanMarkdownText((string) ($row[0] ?? '')));
            $rowLabel = $firstColIsStt
                ? ('Dòng ' . ($rawFirst !== '' ? $rawFirst : $rNum))
                : ($rawFirst !== '' ? $rawFirst : "Dòng {$rNum}");
            $rowSlug = $this->makeUniqueId($this->slugify($rowLabel, 24, 'dong_' . $rNum), $rowUsed, 28);
            $rowsDef[] = ['value' => $rowSlug, 'label' => $rowLabel, 'page' => $pageNo];

            $rowLineIdx = $rowLineIndices[$rOffset + 1] ?? min($tblEnd, $tblStart + $rOffset + 1);
            $rowBbox = $this->resolveFieldBboxNorm($rowLineIdx, $rowLineIdx, $wordsByLine, $totalLines, $fallbackBox);

            foreach ($cols as $colInfo) {
                $cellVal = $this->cleanBlankPlaceholder($this->cleanMarkdownText((string) ($row[$colInfo['col_index']] ?? '')));
                $cellKey = $this->makeUniqueId("{$tableId}.{$rowSlug}.{$colInfo['value']}", $seenIds, 110);
                $cellWords = $this->sliceFieldWords($cellVal, $rowLineIdx, $rowLineIdx, $wordsByLine);
                $cellBbox = $this->unionWordsNormBox($cellWords) ?? $rowBbox;

                $fieldValues[] = [
                    'field_key' => $cellKey,
                    'page_no' => $pageNo,
                    'type' => 'text_line',
                    'ocr_text' => $cellVal,
                    'ocr_conf' => null,
                    'bbox_norm' => $cellBbox,
                    'words' => $cellWords,
                ];
                $fieldBboxes[$cellKey] = $cellBbox;
            }
        }

        if (empty($rowsDef)) {
            return;
        }

        $tableLabel = $curQ !== null && $curQ['prompt'] !== ''
            ? $curQ['prompt']
            : ($firstHeader !== '' && ! $firstColIsStt ? $firstHeader : ($curSection !== '' ? $curSection : "Bảng {$tblCounter}"));

        $schemaFields[] = [
            'id' => $tableId,
            'page' => $pageNo,
            'question' => $curQ !== null ? $curQ['heading'] : "Bảng {$tblCounter}",
            'label' => $tableLabel,
            'type' => 'table',
            'columns' => array_map(static fn ($c) => ['value' => $c['value'], 'label' => $c['label']], $cols),
            'rows' => $rowsDef,
            'verbatim' => false,
            'pii' => false,
        ];
    }

    /**
     * Thu thập các phần tử p/tbl trực tiếp (và bên trong sdt content-control) từ w:body.
     *
     * @return array<int, DOMElement>
     */
    private function collectDocxBodyElements(DOMElement $container): array
    {
        $result = [];
        foreach ($container->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            if ($child->localName === 'p' || $child->localName === 'tbl') {
                $result[] = $child;
            } elseif ($child->localName === 'sdt') {
                foreach ($child->childNodes as $sdtChild) {
                    if ($sdtChild instanceof DOMElement && $sdtChild->localName === 'sdtContent') {
                        $result = array_merge($result, $this->collectDocxBodyElements($sdtChild));
                    }
                }
            }
        }

        return $result;
    }

    private function extractDocxParagraphText(DOMNode $node): string
    {
        $parts = [];
        $walk = function (DOMNode $n) use (&$walk, &$parts): void {
            if ($n instanceof DOMElement) {
                $ln = $n->localName;
                if ($ln === 't' || $ln === 'instrText') {
                    $parts[] = $n->textContent;

                    return;
                }
                if ($ln === 'tab') {
                    $parts[] = "\t";

                    return;
                }
                if ($ln === 'br' || $ln === 'cr') {
                    if ($n->getAttributeNS(self::W_NS, 'type') !== 'page' && $n->getAttribute('w:type') !== 'page') {
                        $parts[] = "\n";
                    }

                    return;
                }
                if ($ln === 'checkbox' && $n->namespaceURI === self::W14_NS) {
                    $checkedVal = '0';
                    foreach ($n->childNodes as $sub) {
                        if ($sub instanceof DOMElement && $sub->localName === 'checked') {
                            $checkedVal = (string) ($sub->getAttributeNS(self::W14_NS, 'val') ?: $sub->getAttribute('w14:val'));
                        }
                    }
                    $parts[] = $checkedVal === '1' ? '☒ ' : '☐ ';

                    return;
                }
            }
            foreach ($n->childNodes as $child) {
                $walk($child);
            }
        };
        $walk($node);

        return implode('', $parts);
    }

    private function docxNodeHasPageBreakBefore(DOMElement $p): bool
    {
        foreach ($p->getElementsByTagNameNS(self::W_NS, 'pageBreakBefore') as $el) {
            $val = strtolower((string) ($el->getAttributeNS(self::W_NS, 'val') ?: $el->getAttribute('w:val')));
            if ($val !== '0' && $val !== 'false') {
                return true;
            }
        }

        return false;
    }

    private function docxNodeHasPageBreakAfter(DOMElement $p): bool
    {
        foreach ($p->getElementsByTagNameNS(self::W_NS, 'br') as $br) {
            $type = strtolower((string) ($br->getAttributeNS(self::W_NS, 'type') ?: $br->getAttribute('w:type')));
            if ($type === 'page') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function extractDocxTableMatrix(DOMElement $tbl): array
    {
        $matrix = [];
        foreach ($tbl->childNodes as $tr) {
            if (! $tr instanceof DOMElement || $tr->localName !== 'tr') {
                continue;
            }
            $row = [];
            foreach ($tr->childNodes as $tc) {
                if (! $tc instanceof DOMElement || $tc->localName !== 'tc') {
                    continue;
                }
                $cellParts = [];
                foreach ($tc->childNodes as $sub) {
                    if ($sub instanceof DOMElement && $sub->localName === 'p') {
                        $txt = trim($this->normalizeText($this->extractDocxParagraphText($sub)));
                        if ($txt !== '') {
                            $cellParts[] = $txt;
                        }
                    }
                }
                $row[] = implode(' ', $cellParts);
            }
            if (array_filter($row, static fn ($c) => trim($c) !== '')) {
                $matrix[] = $row;
            }
        }

        return $matrix;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function parseHtmlTableMatrix(string $html): array
    {
        $prevErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $loaded = @$dom->loadHTML('<?xml encoding="UTF-8"?>' . $html, LIBXML_NONET | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prevErrors);

        if (! $loaded) {
            return [];
        }

        $matrix = [];
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $row = [];
            foreach ($tr->childNodes as $cell) {
                if (! $cell instanceof DOMElement) {
                    continue;
                }
                $tag = strtolower($cell->tagName);
                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }
                $row[] = trim($this->normalizeText(preg_replace('/\s+/u', ' ', $cell->textContent) ?? $cell->textContent));
            }
            if (array_filter($row, static fn ($c) => $c !== '')) {
                $matrix[] = $row;
            }
        }

        return $matrix;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function isMarkdownTableStart(array $lines, int $idx): bool
    {
        if (! isset($lines[$idx + 1])) {
            return false;
        }
        $cur = trim($lines[$idx]);
        $next = trim($lines[$idx + 1]);

        return $this->looksLikeMarkdownTableRow($cur) && $this->isMarkdownTableSeparator($next);
    }

    private function looksLikeMarkdownTableRow(string $line): bool
    {
        return str_contains($line, '|') && substr_count($line, '|') >= 2;
    }

    private function isMarkdownTableSeparator(string $line): bool
    {
        if (! str_contains($line, '-')) {
            return false;
        }
        $trimmed = trim($line, "| \t");

        return $trimmed !== '' && (bool) preg_match('/^[\-\:\|\s]+$/', $trimmed);
    }

    /**
     * @return array<int, string>
     */
    private function splitMarkdownTableRow(string $line): array
    {
        $trimmed = trim($line);
        if (str_starts_with($trimmed, '|')) {
            $trimmed = substr($trimmed, 1);
        }
        if (str_ends_with($trimmed, '|')) {
            $trimmed = substr($trimmed, 0, -1);
        }

        return array_map('trim', explode('|', $trimmed));
    }

    /**
     * @param  array<int, array<int, string>>  $matrix
     */
    private function isTwoColumnKeyValueTable(array $matrix, int $colCount): bool
    {
        if ($colCount !== 2 || count($matrix) > 30) {
            return false;
        }

        $firstHeader = trim((string) ($matrix[0][0] ?? ''));
        if ($this->isIndexHeader($firstHeader)) {
            return false;
        }

        $nonNumericLabels = 0;
        foreach (array_slice($matrix, 1) as $row) {
            $c0 = trim((string) ($row[0] ?? ''));
            if ($c0 !== '' && ! preg_match('/^\d+[\.\)]?$/', $c0)) {
                $nonNumericLabels++;
            }
        }

        return $nonNumericLabels >= 1;
    }

    private function looksLikeKeyValueTableHeader(string $c0, string $c1): bool
    {
        $l0 = $this->stripAccentsLower($c0);
        $l1 = $this->stripAccentsLower($c1);

        $h0 = ['thong tin', 'chi tieu', 'hang muc', 'truong', 'muc', 'noi dung', 'cau hoi', 'stt'];
        $h1 = ['gia tri', 'noi dung', 'ket qua', 'tra loi', 'ghi chu', 'thong tin'];

        return in_array($l0, $h0, true) && in_array($l1, $h1, true);
    }

    private function isIndexHeader(string $header): bool
    {
        $low = trim($this->stripAccentsLower($header), ". \t#");

        return in_array($low, ['stt', 'tt', 'no', 'so tt', ''], true);
    }

    /**
     * @return array{num: int, heading: string, prompt: string}|null
     */
    private function matchQuestionLine(string $line, bool $allowBareNumbered = false): ?array
    {
        if (preg_match('/^(?:Câu|Cau|Question|Mục|Muc)\s+(\d{1,3})\s*[\.\:\)\-]?\s*(.*)$/iu', $line, $m)) {
            $num = (int) $m[1];
            $prefix = mb_stripos($line, 'mục') === 0 || mb_stripos($line, 'muc') === 0 ? 'Mục' : 'Câu';

            return [
                'num' => $num,
                'heading' => "{$prefix} {$num}",
                'prompt' => trim((string) $m[2]),
            ];
        }

        if ($allowBareNumbered && preg_match('/^(\d{1,2})\s*[\.\)]\s+(.{3,})$/u', $line, $m)) {
            $prompt = trim((string) $m[2]);
            // Tránh nhầm dòng số lượng kiểu "1.5 ha" hay danh sách ngắn chỉ có giá trị
            if (! preg_match('/^\d/', $prompt)) {
                $num = (int) $m[1];

                return [
                    'num' => $num,
                    'heading' => "Câu {$num}",
                    'prompt' => $prompt,
                ];
            }
        }

        return null;
    }

    /**
     * Phân tích các lựa chọn checkbox trên 1 dòng (hỗ trợ ☐, ☑, ☒, ✓, ✔, [ ], [x], - [x] ...).
     *
     * @return array<int, array{label: string, checked: bool, is_other: bool, other_value: string}>
     */
    private function parseCheckboxItems(string $line): array
    {
        $clean = trim((string) preg_replace('/^[\-\*\•\>]\s*/u', '', trim($line)));
        $pattern = '/(☐|□|☑|☒|✓|✔|\[\s*[xX✓✔]?\s*\]|\(\s*[xX✓✔]?\s*\))/u';

        if (! preg_match_all($pattern, $clean, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        // Bỏ qua dấu tick nằm giữa câu prose không phải đầu mục/chuỗi checkbox
        $firstOffset = (int) $matches[0][0][1];
        if ($firstOffset > 2) {
            $prefix = trim(substr($clean, 0, $firstOffset));
            if ($prefix !== '' && ! preg_match('/^[\(\-\*•\d\.\)\s]+$/u', $prefix)) {
                return [];
            }
        }

        $items = [];
        $count = count($matches[0]);
        for ($k = 0; $k < $count; $k++) {
            $marker = (string) $matches[0][$k][0];
            $startPos = (int) $matches[0][$k][1] + strlen($marker);
            $endPos = ($k + 1 < $count) ? (int) $matches[0][$k + 1][1] : strlen($clean);
            $rawOpt = substr($clean, $startPos, max(0, $endPos - $startPos));
            $optText = trim($this->cleanMarkdownText($rawOpt), " \t;,");
            if ($optText === '') {
                continue;
            }

            $isChecked = in_array($marker, ['☑', '☒', '✓', '✔'], true)
                || (bool) preg_match('/^[\[\(]\s*[xX✓✔]\s*[\]\)]$/u', $marker);

            $isOther = false;
            $otherValue = '';
            $lowOpt = $this->stripAccentsLower($optText);
            if (preg_match('/^(?:khac|y kien khac|muc khac)\b(.*)$/u', $lowOpt)) {
                $isOther = true;
                if (preg_match('/^([^:]{2,40}):\s*(.*)$/u', $optText, $om)) {
                    $optText = trim($om[1]);
                    $otherValue = $this->cleanBlankPlaceholder(trim($om[2]));
                } else {
                    $optText = trim((string) preg_replace('/[.\x{2026}_]{3,}.*$/u', '', $optText));
                }
            } else {
                $optText = trim((string) preg_replace('/[.\x{2026}_]{3,}$/u', '', $optText), ": \t");
            }

            if ($optText === '') {
                continue;
            }

            $items[] = [
                'label' => $optText,
                'checked' => $isChecked,
                'is_other' => $isOther,
                'other_value' => $otherValue,
            ];
        }

        return $items;
    }

    /**
     * Tách 1 hoặc nhiều cặp "Nhãn: Giá trị" trên cùng dòng (hỗ trợ tab, 3+ dấu cách, hoặc dấu ;).
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function extractKeyValuePairs(string $line): array
    {
        $stripped = trim((string) preg_replace('/^[\-\*\•\+]\s+/u', '', trim($line)));
        if ($stripped === '' || ! str_contains($stripped, ':')) {
            return [];
        }

        // Thử tách các trường ngang cách nhau bằng tab hoặc ≥ 3 dấu cách (vd: "Họ tên: Nguyễn Văn A    Tuổi: 45")
        $segments = preg_split('/(?:\t+|\s{3,})/u', $stripped) ?: [$stripped];
        if (count($segments) > 1) {
            $allMatched = true;
            $parsed = [];
            foreach ($segments as $seg) {
                $single = $this->extractSingleKeyValue(trim($seg));
                if ($single === null) {
                    $allMatched = false;
                    break;
                }
                $parsed[] = $single;
            }
            if ($allMatched && ! empty($parsed)) {
                return $parsed;
            }
        }

        $single = $this->extractSingleKeyValue($stripped);

        return $single !== null ? [$single] : [];
    }

    /**
     * @return array{label: string, value: string}|null
     */
    private function extractSingleKeyValue(string $text): ?array
    {
        $clean = trim((string) preg_replace('/^[\-\*\•\+]\s+/u', '', trim($text)));
        if ($clean === '' || ! str_contains($clean, ':')) {
            return null;
        }

        // Bỏ qua URL hoặc dấu giờ ở đầu dòng
        if (preg_match('/^https?:\/\//i', $clean) || preg_match('/^\d{1,2}:\d{2}\b/', $clean)) {
            return null;
        }

        if (! preg_match('/^(\p{L}[^:\n]{1,74}?)\s*:\s*(.*)$/u', $clean, $m)) {
            return null;
        }

        $label = trim($this->cleanMarkdownText($m[1]), " \t-•*");
        $rawVal = trim((string) $m[2]);

        if ($label === '' || mb_strlen($label) < 2 || mb_strlen($label) > 75) {
            return null;
        }

        // Tránh nhận nhầm câu văn dài có dấu hai chấm giải thích (vd: 12+ từ trước dấu :)
        $wordCount = count(preg_split('/\s+/u', $label) ?: []);
        if ($wordCount > 11 && ! str_contains($label, '?')) {
            return null;
        }

        $value = $this->cleanBlankPlaceholder($this->cleanMarkdownText($rawVal));

        return ['label' => $label, 'value' => $value];
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function hasSubItemsNext(array $lines, int $nextIdx): bool
    {
        $count = count($lines);
        for ($k = $nextIdx; $k < min($count, $nextIdx + 4); $k++) {
            $t = trim($lines[$k]);
            if ($t === '') {
                continue;
            }
            if (! empty($this->parseCheckboxItems($t))) {
                return true;
            }
            if (preg_match('/^[\-\*\•\+]\s+/u', $t) && ! empty($this->extractKeyValuePairs($t))) {
                return true;
            }

            return false;
        }

        return false;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function startsNewBlock(array $lines, int $idx): bool
    {
        $t = trim($lines[$idx]);
        if ($t === '' || $this->isMarkdownHorizontalRule($t)) {
            return true;
        }
        if (preg_match('/^#{1,6}\s+/', $t) || preg_match('/<table\b/i', $t) || $this->isMarkdownTableStart($lines, $idx)) {
            return true;
        }
        if (! empty($this->parseCheckboxItems($t))) {
            return true;
        }
        $clean = $this->cleanMarkdownText($t);
        if ($this->matchQuestionLine($clean, true) !== null) {
            return true;
        }

        return ! empty($this->extractKeyValuePairs($clean));
    }

    /**
     * @return array{0: string, 1: bool, 2: bool} [type, verbatim, pii]
     */
    private function inferFieldMeta(string $label): array
    {
        $low = $this->stripAccentsLower($label);

        if (str_contains($low, 'chu ky') || str_contains($low, 'ky ten') || str_contains($low, 'ky nhan') || str_starts_with($low, 'ky ')) {
            return ['signature', false, true];
        }
        if (str_contains($low, 'ma phieu') || str_contains($low, 'so phieu') || str_contains($low, 'ma ho')) {
            return ['form_code', false, false];
        }
        if (str_contains($low, 'dien thoai') || preg_match('/\b(sdt|tel|mobile|phone)\b/', $low)) {
            return ['phone', false, true];
        }
        if (str_contains($low, 'ho ten') || str_contains($low, 'ho va ten') || str_contains($low, 'chu ho') || str_contains($low, 'nguoi tra loi') || str_contains($low, 'cccd') || str_contains($low, 'cmnd')) {
            return ['text_line', false, true];
        }
        if (str_contains($low, 'ngay ') || str_contains($low, 'nam sinh') || $low === 'ngay' || str_contains($low, 'ngay thang')) {
            return ['date', false, false];
        }
        if (str_contains($low, 'ty le') || str_contains($low, 'phan tram') || str_contains($label, '%')) {
            return ['percent', false, false];
        }
        if (str_contains($low, 'chi phi') || str_contains($low, 'so tien') || str_contains($low, 'thu nhap') || str_contains($low, 'gia ban') || str_contains($low, 'tong tien')) {
            return ['money', false, false];
        }
        if (str_contains($low, 'dien tich') || str_contains($low, 'so luong') || str_contains($low, 'so cay') || str_contains($low, 'tuoi') || str_contains($low, 'nang suat') || str_contains($low, 'san luong') || str_contains($low, 'so lan')) {
            return ['number', false, false];
        }

        $verbatim = str_contains($low, 'nguyen van') || str_contains($low, 'tinh huong') || str_contains($low, 'de xuat') || str_contains($low, 'kien nghi') || str_contains($low, 'mo ta') || str_contains($low, 'giai thich');

        return [$verbatim ? 'text_block' : 'text_line', $verbatim, false];
    }

    /**
     * @param  array{code: ?string, location: ?string, surveyor: ?string}  $metadata
     */
    private function captureMetadataHint(array &$metadata, string $label, string $type, string $value): void
    {
        if ($value === '') {
            return;
        }
        $low = $this->stripAccentsLower($label);

        if ($metadata['code'] === null && ($type === 'form_code' || str_contains($low, 'ma phieu'))) {
            $metadata['code'] = mb_substr($value, 0, 64);
        } elseif ($metadata['location'] === null && (str_contains($low, 'dia diem') || str_contains($low, 'dia chi') || str_contains($low, 'thon') || str_contains($low, 'xa/'))) {
            $metadata['location'] = mb_substr($value, 0, 255);
        } elseif ($metadata['surveyor'] === null && (str_contains($low, 'nguoi dieu tra') || str_contains($low, 'dieu tra vien') || str_contains($low, 'nguoi lap'))) {
            $metadata['surveyor'] = mb_substr($value, 0, 255);
        }
    }

    public function cleanMarkdownText(string $text): string
    {
        $s = $this->normalizeText($text);
        $s = (string) preg_replace('/<br\s*\/?>/i', "\n", $s);
        $s = (string) preg_replace('/<\/?(?:b|strong|i|em|u|sup|sub|span|p|div)[^>]*>/i', '', $s);
        $s = (string) preg_replace('/^\s*#{1,6}\s+/mu', '', $s);
        $s = (string) preg_replace('/^\s*>\s?/mu', '', $s);
        $s = (string) preg_replace('/\*\*([^*\n]+?)\*\*/u', '$1', $s);
        $s = (string) preg_replace('/__([^_\n]+?)__/u', '$1', $s);
        $s = (string) preg_replace('/(?<!\*)\*([^*\n]+?)\*(?!\*)/u', '$1', $s);
        $s = (string) preg_replace('/`([^`\n]+?)`/u', '$1', $s);
        $s = str_replace('**', '', $s);

        return trim($s);
    }

    private function cleanBlankPlaceholder(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $this->isPureBlankLine($trimmed)) {
            return '';
        }

        // Bỏ chuỗi dấu chấm/gạch chân kéo dài ở cuối (vd: "3,5 sào ........")
        $cleaned = (string) preg_replace('/[\s]*[.\x{2026}_]{3,}[\s]*$/u', '', $trimmed);

        return trim($cleaned);
    }

    private function isPureBlankLine(string $line): bool
    {
        return (bool) preg_match('/^[.\x{2026}_\-\s\t]{3,}$/u', trim($line));
    }

    private function isMarkdownHorizontalRule(string $line): bool
    {
        return (bool) preg_match('/^(?:[-*_]\s*){3,}$/', trim($line));
    }

    private function looksLikeUppercaseTitle(string $line): bool
    {
        $len = mb_strlen($line);
        if ($len < 6 || $len > 140) {
            return false;
        }
        $letters = (string) preg_replace('/[^\p{L}]/u', '', $line);
        if (mb_strlen($letters) < 4) {
            return false;
        }

        return mb_strtoupper($letters, 'UTF-8') === $letters;
    }

    /**
     * Lập chỉ mục danh sách từ OCR theo từng dòng của $rawMarkdown (hỗ trợ cả UTF-16 `start` của LlamaParse).
     *
     * @param  array<int, string>  $lines
     * @param  array<int, array<string, mixed>>  $pageWords
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function indexWordsByLine(string $fullText, array $lines, array $pageWords): array
    {
        if (empty($pageWords)) {
            return [];
        }

        $lineRanges = [];
        $utf16Cursor = 0;
        foreach ($lines as $idx => $ln) {
            $lnUtf16 = $this->utf16Length($ln);
            $lineRanges[$idx] = [$utf16Cursor, $utf16Cursor + $lnUtf16];
            $utf16Cursor += $lnUtf16 + 1; // +1 cho ký tự '\n'
        }

        $byLine = [];
        $searchCursor = 0;
        $fullLen = mb_strlen($fullText, 'UTF-8');

        foreach ($pageWords as $word) {
            if (! is_array($word) || ! isset($word['text']) || trim((string) $word['text']) === '') {
                continue;
            }

            $wStartUtf16 = null;
            if (isset($word['start']) && is_numeric($word['start'])) {
                $wStartUtf16 = (int) $word['start'];
            } else {
                $tok = (string) $word['text'];
                $foundPos = mb_strpos($fullText, $tok, min($searchCursor, $fullLen), 'UTF-8');
                if ($foundPos !== false) {
                    $wStartUtf16 = $this->utf16Length(mb_substr($fullText, 0, $foundPos, 'UTF-8'));
                    $searchCursor = $foundPos + mb_strlen($tok, 'UTF-8');
                }
            }

            $assignedLine = 0;
            if ($wStartUtf16 !== null) {
                foreach ($lineRanges as $lIdx => [$lStart, $lEnd]) {
                    if ($wStartUtf16 >= $lStart && $wStartUtf16 <= $lEnd + 1) {
                        $assignedLine = $lIdx;
                        break;
                    }
                    if ($wStartUtf16 > $lEnd) {
                        $assignedLine = $lIdx;
                    }
                }
            }

            $byLine[$assignedLine][] = $word;
        }

        return $byLine;
    }

    /**
     * Tính khung tọa độ chuẩn hóa [x, y, w, h] cho trường dựa trên hợp các từ OCR hoặc lát cắt tỷ lệ theo dòng.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $wordsByLine
     * @param  array<int, float>  $fallbackBox
     * @return array<int, float>
     */
    private function resolveFieldBboxNorm(
        int $startLine,
        int $endLine,
        array $wordsByLine,
        int $totalLines,
        array $fallbackBox
    ): array {
        $collected = [];
        for ($l = max(0, $startLine); $l <= max($startLine, $endLine); $l++) {
            foreach (($wordsByLine[$l] ?? []) as $w) {
                $collected[] = $w;
            }
        }

        $union = $this->unionWordsNormBox($collected);
        if ($union !== null) {
            return $union;
        }

        [$fx, $fy, $fw, $fh] = $fallbackBox;
        $denom = max(1, $totalLines);
        $y0 = $fy + ($fh * (max(0, $startLine) / $denom));
        $y1 = $fy + ($fh * (min($denom, max($startLine, $endLine) + 1) / $denom));

        $x = max(0.0, min(0.95, $fx));
        $y = max(0.0, min(0.98, $y0));
        $w = max(0.05, min(1.0 - $x, $fw));
        $h = max(0.02, min(1.0 - $y, max(0.025, $y1 - $y0)));

        return [
            round($x, 5),
            round($y, 5),
            round($w, 5),
            round($h, 5),
        ];
    }

    /**
     * Cắt danh sách word grounding tương ứng với văn bản sạch của trường và tính lại offset UTF-16 `start`.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $wordsByLine
     * @return array<int, array<string, mixed>>
     */
    private function sliceFieldWords(string $cleanValue, int $startLine, int $endLine, array $wordsByLine): array
    {
        if ($cleanValue === '') {
            return [];
        }

        $pool = [];
        for ($l = max(0, $startLine); $l <= max($startLine, $endLine); $l++) {
            foreach (($wordsByLine[$l] ?? []) as $w) {
                $pool[] = $w;
            }
        }

        if (empty($pool)) {
            return [];
        }

        if (! preg_match_all('/[^\W_]+/u', $cleanValue, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $out = [];
        $poolIdx = 0;
        $poolCount = count($pool);

        foreach ($matches[0] as [$tok, $byteOffset]) {
            $tokFold = mb_strtolower($this->normalizeText((string) $tok), 'UTF-8');
            $matchedWord = null;
            for ($p = $poolIdx; $p < $poolCount; $p++) {
                $candText = mb_strtolower($this->normalizeText((string) ($pool[$p]['text'] ?? '')), 'UTF-8');
                $candClean = trim($candText, ".,;:!?\"'()[]{}");
                if ($candText === $tokFold || $candClean === $tokFold) {
                    $matchedWord = $pool[$p];
                    $poolIdx = $p + 1;
                    break;
                }
            }
            if ($matchedWord === null) {
                continue;
            }

            $prefix = substr($cleanValue, 0, (int) $byteOffset);
            $copy = $matchedWord;
            $copy['text'] = (string) $tok;
            $copy['start'] = $this->utf16Length($prefix);
            $out[] = $copy;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $words
     * @return array<int, float>|null
     */
    private function unionWordsNormBox(array $words): ?array
    {
        $x0 = null;
        $y0 = null;
        $x1 = null;
        $y1 = null;

        foreach ($words as $w) {
            $bn = $this->sanitizeNormBox($w['bbox_norm'] ?? null);
            if ($bn === null) {
                continue;
            }
            $x0 = $x0 === null ? $bn[0] : min($x0, $bn[0]);
            $y0 = $y0 === null ? $bn[1] : min($y0, $bn[1]);
            $x1 = $x1 === null ? ($bn[0] + $bn[2]) : max($x1, $bn[0] + $bn[2]);
            $y1 = $y1 === null ? ($bn[1] + $bn[3]) : max($y1, $bn[1] + $bn[3]);
        }

        if ($x0 === null || $y0 === null || $x1 === null || $y1 === null) {
            return null;
        }

        $w = max(0.01, min(1.0 - $x0, $x1 - $x0));
        $h = max(0.01, min(1.0 - $y0, $y1 - $y0));

        return [round($x0, 5), round($y0, 5), round($w, 5), round($h, 5)];
    }

    /**
     * @return array<int, float>|null
     */
    private function sanitizeNormBox(mixed $box): ?array
    {
        if (! is_array($box) || count($box) !== 4) {
            return null;
        }
        $vals = array_map('floatval', array_values($box));
        if ($vals[2] <= 0 || $vals[3] <= 0) {
            return null;
        }
        $x = max(0.0, min(0.99, $vals[0]));
        $y = max(0.0, min(0.99, $vals[1]));
        $w = max(0.005, min(1.0 - $x, $vals[2]));
        $h = max(0.005, min(1.0 - $y, $vals[3]));

        return [$x, $y, $w, $h];
    }

    private function utf16Length(string $s): int
    {
        if ($s === '') {
            return 0;
        }

        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    private function normalizeText(string $s): string
    {
        return UnicodeNormalizer::nfc($s) ?? $s;
    }

    private function stripAccentsLower(string $s): string
    {
        return strtolower(Str::ascii($this->normalizeText($s)));
    }

    private function slugify(string $text, int $maxLen = 36, string $fallback = 'truong'): string
    {
        $slug = str_replace('-', '_', Str::slug($this->normalizeText($text), '_'));
        $slug = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($slug)), '_');
        if ($slug === '') {
            return $fallback;
        }

        return substr($slug, 0, max(4, $maxLen));
    }

    /**
     * @param  array<string, bool>  $seen
     */
    private function makeUniqueId(string $base, array &$seen, int $maxLen = 96): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9_.]+/', '_', strtolower($base)), '_.');
        if ($clean === '') {
            $clean = 'truong';
        }
        $clean = substr($clean, 0, max(8, $maxLen));

        if (! isset($seen[$clean])) {
            $seen[$clean] = true;

            return $clean;
        }

        $suffix = 2;
        while (true) {
            $tail = '_' . $suffix;
            $candidate = substr($clean, 0, max(4, $maxLen - strlen($tail))) . $tail;
            if (! isset($seen[$candidate])) {
                $seen[$candidate] = true;

                return $candidate;
            }
            $suffix++;
        }
    }
}
