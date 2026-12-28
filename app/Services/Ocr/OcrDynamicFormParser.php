<?php

namespace App\Services\Ocr;

use App\Support\UnicodeNormalizer;
use Illuminate\Support\Str;

/**
 * Bộ phân tích cấu trúc biểu mẫu động (tiêu đề, Nhãn: Giá trị, Câu N, checkbox, bảng, word grounding)
 * dùng chung cho OCR Tự Do (Freeform), nhập mẫu từ .docx/.md/.pdf và tải phiếu từ .md.
 */
class OcrDynamicFormParser
{
    private readonly OcrDocumentFileReader $fileReader;

    public function __construct(?OcrDocumentFileReader $fileReader = null)
    {
        $this->fileReader = $fileReader ?? new OcrDocumentFileReader();
    }

    public function isValidUtf8MarkdownContent(string $content): bool
    {
        return $this->fileReader->isValidUtf8MarkdownContent($content);
    }

    public function isValidPdfFile(string $filePath): bool
    {
        return $this->fileReader->isValidPdfFile($filePath);
    }

    public function isValidDocxArchive(string $filePath): bool
    {
        return $this->fileReader->isValidDocxArchive($filePath);
    }

    /**
     * Phân tích file `.docx` qua chuyển đổi XML -> Markdown rồi dùng chung bộ trích xuất cấu trúc chuẩn.
     *
     * @return array<string, mixed>
     */
    public function parseDocxFile(string $filePath, string $originalFilename = 'template.docx'): array
    {
        $markdown = $this->fileReader->docxToMarkdown($filePath);

        return $this->parseMarkdownToTemplateSchema($markdown, $originalFilename, true);
    }

    /**
     * Phân tích nội dung file Markdown (`.md`) thành cấu trúc mẫu phiếu chuẩn
     * (hỗ trợ cả Markdown tự do lẫn Markdown xuất từ hệ thống có `<!-- ocr-field -->`).
     *
     * @return array<string, mixed>
     */
    public function parseMarkdownToTemplateSchema(
        string $markdown,
        string $originalFilename = 'template.md',
        bool $allowEmptyFallback = false
    ): array {
        if (! $allowEmptyFallback && ! $this->fileReader->isValidUtf8MarkdownContent($markdown)) {
            throw new OcrServiceException('Tệp Markdown rỗng hoặc không phải văn bản UTF-8 hợp lệ.', 422);
        }

        $stem = pathinfo($originalFilename ?: 'template.md', PATHINFO_FILENAME);
        $suggestedTid = $this->slugify($stem, 48, 'mau_custom');
        $normalized = str_replace(["\r\n", "\r"], "\n", $this->normalizeText($markdown));
        $audience = $this->extractAudienceHint($normalized);

        $pageChunks = $this->fileReader->splitMarkdownPages($normalized);
        $hasExplicitPages = count($pageChunks) > 1;
        $title = '';
        $fields = [];
        $seenIds = [];

        foreach ($pageChunks as $pIdx => $chunk) {
            $pno = $pIdx + 1;
            $parsed = $this->extractStructuredPage($this->stripAudienceLine($chunk), $pno);
            if ($title === '' && ! empty($parsed['title'])) {
                $title = (string) $parsed['title'];
            }
            $this->appendNormalizedTemplateFields($parsed['schema_fields'], $pno, $fields, $seenIds);
        }

        return $this->finalizeTemplateSchema(
            $suggestedTid,
            $title,
            $stem,
            $audience,
            $fields,
            count($pageChunks),
            ! $hasExplicitPages
        );
    }

    /**
     * Xây dựng cấu trúc mẫu phiếu nhiều trang từ kết quả OCR PDF (`POST /v1/process` chế độ `freeform`).
     *
     * @param  array<int, array<string, mixed>>  $pagesData
     * @return array<string, mixed>
     */
    public function buildTemplateSchemaFromOcrPages(array $pagesData, string $originalFilename = 'template.pdf'): array
    {
        $stem = pathinfo($originalFilename ?: 'template.pdf', PATHINFO_FILENAME);
        $suggestedTid = $this->slugify($stem, 48, 'mau_pdf');
        $title = '';
        $audience = '';
        $fields = [];
        $seenIds = [];
        $maxPageNo = 1;

        foreach ($pagesData as $idx => $pageData) {
            if (! is_array($pageData)) {
                continue;
            }
            $pno = max(1, (int) ($pageData['page_no'] ?? ($idx + 1)));
            $maxPageNo = max($maxPageNo, $pno);

            $rawFields = is_array($pageData['fields'] ?? null) ? $pageData['fields'] : [];
            $rawText = (string) ($pageData['page_markdown'] ?? ($rawFields[0]['ocr_text'] ?? ''));
            if (trim($rawText) === '') {
                continue;
            }

            if ($audience === '') {
                $audience = $this->extractAudienceHint($rawText);
            }

            $parsed = $this->extractStructuredPage($this->stripAudienceLine($rawText), $pno);
            if ($title === '' && ! empty($parsed['title'])) {
                $title = (string) $parsed['title'];
            }

            if ($parsed['is_structured'] && ! empty($parsed['schema_fields'])) {
                $this->appendNormalizedTemplateFields($parsed['schema_fields'], $pno, $fields, $seenIds);
            } else {
                $fields[] = [
                    'id' => $this->makeUniqueId(sprintf('p%02d.noi_dung', $pno), $seenIds, 96),
                    'page' => $pno,
                    'question' => "Trang {$pno}",
                    'label' => "Nội dung trang {$pno}",
                    'type' => 'text_block',
                    'verbatim' => true,
                    'pii' => false,
                ];
            }
        }

        return $this->finalizeTemplateSchema($suggestedTid, $title, $stem, $audience, $fields, $maxPageNo, false);
    }

    /**
     * Tách và phân tích tệp Markdown 1 hoặc nhiều trang thành các trang dữ liệu biểu mẫu hoàn chỉnh
     * phục vụ tải trực tiếp file `.md` tại `/labeler/ocr/upload`.
     *
     * @return array<string, mixed>
     */
    public function extractStructuredMultiPageMarkdown(string $markdown): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $this->normalizeText($markdown));
        $chunks = $this->fileReader->splitMarkdownPages($normalized);
        $title = null;
        $metadata = ['code' => null, 'location' => null, 'surveyor' => null];
        $allSchemaFields = [];
        $pagesOut = [];

        foreach ($chunks as $idx => $chunk) {
            $pno = $idx + 1;
            $parsed = $this->extractStructuredPage($chunk, $pno);

            if ($title === null && ! empty($parsed['title'])) {
                $title = (string) $parsed['title'];
            }
            foreach (['code', 'location', 'surveyor'] as $metaKey) {
                if ($metadata[$metaKey] === null && ! empty($parsed['metadata'][$metaKey])) {
                    $metadata[$metaKey] = (string) $parsed['metadata'][$metaKey];
                }
            }
            if ($parsed['is_structured']) {
                $allSchemaFields = array_merge($allSchemaFields, $parsed['schema_fields']);
            }

            $pagesOut[] = [
                'page_no' => $pno,
                'markdown' => $chunk,
                'is_structured' => $parsed['is_structured'],
                'schema_fields' => $parsed['schema_fields'],
                'field_values' => $parsed['field_values'],
                'field_bboxes' => $parsed['field_bboxes'],
            ];
        }

        return [
            'title' => $title,
            'metadata' => $metadata,
            'schema_fields' => $allSchemaFields,
            'pages' => $pagesOut,
        ];
    }

    /**
     * Phân tích văn bản/Markdown OCR tự do của 1 trang thành biểu mẫu có cấu trúc
     * kèm tọa độ chuẩn hóa `bbox_norm` và word grounding cho từng trường.
     *
     * @param  array<int, array<string, mixed>>  $pageWords
     * @param  array<int, float>|null  $fallbackBboxNorm
     * @return array<string, mixed>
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
            return $this->unstructuredFallbackResult($pagePrefix, $pageNo, '', $fallbackBox, []);
        }

        if (str_contains($normalized, '<!-- ocr-field ')) {
            $exported = $this->parseExportedOcrMarkdown($normalized, $pageNo, $fallbackBox);
            if ($exported !== null) {
                return $exported;
            }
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

        $uniqueId = fn (string $base): string => $this->makeUniqueId($base, $seenIds, 108);

        $emitField = function (
            array $schemaDef,
            string $valueText,
            int $startLine,
            int $endLine,
            ?array $inkRatios = null
        ) use (&$schemaFields, &$fieldValues, &$fieldBboxes, &$metadata, $wordsByLine, $totalLines, $fallbackBox, $pageNo): void {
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
        $curQ = null;
        $pendingProse = null;
        $tblCounter = 0;

        $flushProse = function () use (&$pendingProse, $emitField, $uniqueId, $pagePrefix, $pageNo): void {
            if ($pendingProse === null) {
                return;
            }
            $text = trim(implode("\n", array_filter(array_map('trim', $pendingProse['lines']), static fn ($s) => $s !== '')));
            if ($text !== '') {
                $lbl = $pendingProse['label'] !== '' ? $pendingProse['label'] : "Nội dung trang {$pageNo}";
                $fid = $uniqueId("{$pagePrefix}." . $this->slugify($lbl, 36, 'noi_dung'));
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
                $emitField([
                    'id' => $uniqueId(sprintf('%s.c%02d.tra_loi', $pagePrefix, $curQ['num'])),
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
                    $pendingProse['had_gap'] = true;
                }
                $i++;
                continue;
            }

            // 1A. HTML <table>
            if (preg_match('/<table\b/i', $trimmed)) {
                $flushProse();
                $tblStart = $i;
                $htmlBuf = $rawLine;
                while ($i + 1 < $totalLines && ! preg_match('/<\/table>/i', $htmlBuf)) {
                    $i++;
                    $htmlBuf .= "\n" . $lines[$i];
                }
                $matrix = $this->fileReader->parseHtmlTableMatrix($htmlBuf);
                if (count($matrix) >= 2 && max(array_map('count', $matrix)) >= 2) {
                    $structuredHit = true;
                    $tblCounter++;
                    $this->emitTableBlock($matrix, $tblStart, $i, $tblCounter, $pageNo, $pagePrefix, $curQ, $curSection, $schemaFields, $fieldValues, $fieldBboxes, $seenIds, $metadata, $wordsByLine, $totalLines, $fallbackBox);
                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                    }
                }
                $i++;
                continue;
            }

            // 1B. Markdown pipe table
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
                if (count($matrix) >= 2 && max(array_map('count', $matrix)) >= 2) {
                    $structuredHit = true;
                    $tblCounter++;
                    $this->emitTableBlock($matrix, $tblStart, max($tblStart, $j - 1), $tblCounter, $pageNo, $pagePrefix, $curQ, $curSection, $schemaFields, $fieldValues, $fieldBboxes, $seenIds, $metadata, $wordsByLine, $totalLines, $fallbackBox, $tableLineIndices);
                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                    }
                }
                $i = $j;
                continue;
            }

            // 2. Checkbox block (☐/☑/☒/[ ]/[x])
            $firstCb = $this->parseCheckboxItems($trimmed);
            if (! empty($firstCb)) {
                $flushProse();
                $structuredHit = true;
                $cbStart = $i;
                $cbEnd = $i;
                $allItems = $firstCb;
                $j = $i + 1;
                while ($j < $totalLines && trim($lines[$j]) !== '') {
                    $more = $this->parseCheckboxItems(trim($lines[$j]));
                    if (empty($more)) {
                        break;
                    }
                    $allItems = array_merge($allItems, $more);
                    $cbEnd = $j;
                    $j++;
                }
                $this->emitCheckboxBlock($allItems, $cbStart, $cbEnd, $pageNo, $pagePrefix, $curQ, $curSection, $emitField, $uniqueId);
                if ($curQ !== null) {
                    $curQ['has_children'] = true;
                }
                $i = $j;
                continue;
            }

            // 3. Heading / Câu hỏi / Tiêu đề
            $isMdHeading = (bool) preg_match('/^(#{1,6})\s+(.+)$/u', $trimmed, $hMatch);
            $cleanLine = $this->cleanMarkdownText($trimmed);
            if ($cleanLine === '' || $this->isPureBlankLine($cleanLine)) {
                $i++;
                continue;
            }

            $qMatch = $this->matchQuestionLine($cleanLine, $curQ !== null || ! empty($schemaFields));
            if ($qMatch !== null) {
                $flushProse();
                $flushQuestion();
                $structuredHit = true;

                $inlinePair = $this->extractSingleKeyValue($qMatch['prompt']);
                $nextHasSub = $this->hasSubItemsNext($lines, $i + 1);
                if ($inlinePair !== null && ($inlinePair['value'] !== '' || ! $nextHasSub)) {
                    [$ftype, $verbatim, $pii] = $this->inferFieldMeta($inlinePair['label']);
                    $val = $inlinePair['value'];
                    $endLine = $i;
                    $extraLines = [];
                    $j = $i + 1;
                    while ($j < $totalLines && trim($lines[$j]) !== '' && ! $this->startsNewBlock($lines, $j)) {
                        $nextClean = $this->cleanMarkdownText(trim($lines[$j]));
                        if ($nextClean !== '' && ! $this->isPureBlankLine($nextClean)) {
                            $extraLines[] = $nextClean;
                            $endLine = $j;
                        }
                        $j++;
                    }
                    if (! empty($extraLines)) {
                        $val = trim(($val !== '' ? $val . "\n" : '') . implode("\n", $extraLines));
                        $ftype = $ftype === 'text_line' ? 'text_block' : $ftype;
                    }
                    $emitField([
                        'id' => $uniqueId(sprintf('%s.c%02d.%s', $pagePrefix, $qMatch['num'], $this->slugify($inlinePair['label'], 30, 'tra_loi'))),
                        'page' => $pageNo,
                        'question' => $qMatch['heading'],
                        'label' => $inlinePair['label'],
                        'type' => $ftype,
                        'verbatim' => $verbatim || $ftype === 'text_block',
                        'pii' => $pii,
                    ], $val, $i, $endLine);

                    if ($nextHasSub) {
                        $curQ = ['num' => $qMatch['num'], 'heading' => $qMatch['heading'], 'prompt' => $inlinePair['label'], 'start' => $i, 'end' => $endLine, 'answer_lines' => [], 'has_children' => true];
                    }
                    $i = $j;
                    continue;
                }

                $curQ = ['num' => $qMatch['num'], 'heading' => $qMatch['heading'], 'prompt' => $inlinePair !== null ? $inlinePair['label'] : $qMatch['prompt'], 'start' => $i, 'end' => $i, 'answer_lines' => [], 'has_children' => false];
                $i++;
                continue;
            }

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
                    $pendingProse = ['label' => $headingText, 'lines' => [], 'start' => $i, 'end' => $i, 'from_heading' => true];
                }
                $i++;
                continue;
            }

            if ($detectedTitle === null && $pageNo === 1 && empty($schemaFields) && $curQ === null && $this->looksLikeUppercaseTitle($cleanLine) && empty($this->extractKeyValuePairs($cleanLine))) {
                $detectedTitle = mb_substr($cleanLine, 0, 200);
                $curSection = $detectedTitle;
                $structuredHit = true;
                $i++;
                continue;
            }

            // 4. Key-Value lines ("Họ và tên: Trần Thị B")
            $kvPairs = $this->extractKeyValuePairs($cleanLine);
            if (! empty($kvPairs)) {
                $flushProse();
                $structuredHit = true;
                foreach ($kvPairs as $pair) {
                    [$ftype, $verbatim, $pii] = $this->inferFieldMeta($pair['label']);
                    if ($curQ !== null) {
                        $curQ['has_children'] = true;
                        $fid = $uniqueId(sprintf('%s.c%02d.%s', $pagePrefix, $curQ['num'], $this->slugify($pair['label'], 30, 'muc')));
                        $qHead = $curQ['heading'];
                    } else {
                        $fid = $uniqueId(sprintf('%s.%s', $pagePrefix, $this->slugify($pair['label'], 38, 'truong')));
                        $qHead = $curSection !== '' && $curSection !== $detectedTitle ? $curSection : '';
                    }
                    $emitField(['id' => $fid, 'page' => $pageNo, 'question' => $qHead, 'label' => $pair['label'], 'type' => $ftype, 'verbatim' => $verbatim, 'pii' => $pii], $pair['value'], $i, $i);
                }
                $i++;
                continue;
            }

            // 5. Plain text lines
            if ($curQ !== null) {
                $curQ['answer_lines'][] = $cleanLine;
                $curQ['end'] = $i;
                $i++;
                continue;
            }

            if ($pendingProse !== null) {
                if (! empty($pendingProse['had_gap']) && ! $pendingProse['from_heading']) {
                    $structuredHit = true;
                    $flushProse();
                    $pendingProse = ['label' => 'Đoạn ' . (count($schemaFields) + 1), 'lines' => [$cleanLine], 'start' => $i, 'end' => $i, 'from_heading' => false];
                } else {
                    $pendingProse['lines'][] = $cleanLine;
                    $pendingProse['end'] = $i;
                }
            } else {
                $pendingProse = ['label' => $curSection !== '' ? $curSection : '', 'lines' => [$cleanLine], 'start' => $i, 'end' => $i, 'from_heading' => false];
            }
            $i++;
        }

        $flushQuestion();
        $flushProse();

        if (! $structuredHit && count($fieldValues) <= 1) {
            $plainText = trim($this->cleanMarkdownText($normalized));
            $bboxNorm = $this->resolveFieldBboxNorm(0, $totalLines - 1, $wordsByLine, $totalLines, $fallbackBox);

            return $this->unstructuredFallbackResult(
                $pagePrefix,
                $pageNo,
                $plainText,
                $bboxNorm,
                $this->sliceFieldWords($plainText, 0, $totalLines - 1, $wordsByLine),
                $detectedTitle,
                $metadata
            );
        }

        if (empty($fieldValues) && $detectedTitle !== null) {
            $emitField(['id' => $uniqueId("{$pagePrefix}.tieu_de"), 'page' => $pageNo, 'question' => "Trang {$pageNo}", 'label' => 'Tiêu đề tài liệu', 'type' => 'text_line', 'verbatim' => true, 'pii' => false], $detectedTitle, 0, $totalLines - 1);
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

        return trim(str_replace('**', '', $s));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawFields
     * @param  array<int, array<string, mixed>>  $fields
     * @param  array<string, bool>  $seenIds
     */
    private function appendNormalizedTemplateFields(array $rawFields, int $pno, array &$fields, array &$seenIds): void
    {
        foreach ($rawFields as $sf) {
            if (! is_array($sf)) {
                continue;
            }
            $sf['id'] = $this->makeUniqueId($this->stripPagePrefixFromId((string) ($sf['id'] ?? 'truong')), $seenIds, 96);
            $sf['page'] = $pno;
            if (($sf['type'] ?? '') === 'table' && is_array($sf['rows'] ?? null)) {
                foreach ($sf['rows'] as &$r) {
                    if (is_array($r)) {
                        $r['page'] = $pno;
                    }
                }
                unset($r);
            }
            $fields[] = $sf;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function finalizeTemplateSchema(
        string $suggestedTid,
        string $title,
        string $stem,
        string $audience,
        array $fields,
        int $explicitPages,
        bool $autoPaginate
    ): array {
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

        if ($autoPaginate) {
            $totalPages = max(1, min(30, (int) ceil(count($fields) / 8)));
            foreach ($fields as $idx => &$f) {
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
        } else {
            $totalPages = max(1, min(50, $explicitPages));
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
     * @param  array<int, float>  $bboxNorm
     * @param  array<int, array<string, mixed>>  $words
     * @param  array{code: ?string, location: ?string, surveyor: ?string}  $metadata
     * @return array<string, mixed>
     */
    private function unstructuredFallbackResult(
        string $pagePrefix,
        int $pageNo,
        string $plainText,
        array $bboxNorm,
        array $words,
        ?string $title = null,
        array $metadata = ['code' => null, 'location' => null, 'surveyor' => null]
    ): array {
        $fallbackKey = "{$pagePrefix}.noi_dung";

        return [
            'is_structured' => false,
            'title' => $title,
            'metadata' => $metadata,
            'schema_fields' => [],
            'field_values' => [[
                'field_key' => $fallbackKey,
                'page_no' => $pageNo,
                'type' => 'text_block',
                'ocr_text' => $plainText,
                'ocr_conf' => null,
                'bbox_norm' => $bboxNorm,
                'words' => $words,
            ]],
            'field_bboxes' => [$fallbackKey => $bboxNorm],
        ];
    }

    /**
     * @param  array<int, array{label: string, checked: bool, is_other: bool, other_value: string}>  $allItems
     * @param  array<string, mixed>|null  $curQ
     */
    private function emitCheckboxBlock(
        array $allItems,
        int $cbStart,
        int $cbEnd,
        int $pageNo,
        string $pagePrefix,
        ?array $curQ,
        string $curSection,
        callable $emitField,
        callable $uniqueId
    ): void {
        $opts = [];
        $optUsed = [];
        $checkedVals = [];
        $inkRatios = [];
        $hasOther = false;
        $otherText = '';

        foreach ($allItems as $ci) {
            if ($ci['label'] === '') {
                continue;
            }
            $val = $this->makeUniqueId($this->slugify($ci['label'], 32, 'opt_' . (count($opts) + 1)), $optUsed);
            $opts[] = ['value' => $val, 'label' => $ci['label']];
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

        if (empty($opts)) {
            return;
        }

        $qHead = $curQ !== null ? $curQ['heading'] : ($curSection !== '' ? $curSection : 'Lựa chọn');
        $qLabel = $curQ !== null && $curQ['prompt'] !== '' ? $curQ['prompt'] : $qHead;
        $cbPrefix = $curQ !== null ? sprintf('%s.c%02d', $pagePrefix, $curQ['num']) : $pagePrefix;

        $schemaDef = [
            'id' => $uniqueId("{$cbPrefix}.lua_chon"),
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
            $schemaDef['other_field'] = $uniqueId("{$cbPrefix}.khac");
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
                $schemaFields[] = ['id' => $fid, 'page' => $pageNo, 'question' => $curQ !== null ? $curQ['heading'] : ($curSection !== '' ? $curSection : ''), 'label' => $lbl, 'type' => $ftype, 'verbatim' => $verbatim, 'pii' => $pii];
                $fieldValues[] = ['field_key' => $fid, 'page_no' => $pageNo, 'type' => $ftype, 'ocr_text' => $val, 'ocr_conf' => null, 'bbox_norm' => $bbox, 'words' => $this->sliceFieldWords($val, $lineIdx, $lineIdx, $wordsByLine)];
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
            $cols[] = ['value' => $this->makeUniqueId($this->slugify($hLabel, 24, 'cot_' . $c), $colUsed, 28), 'label' => $hLabel, 'col_index' => $c];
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
        foreach (array_slice($matrix, 1) as $rOffset => $row) {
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

                $fieldValues[] = ['field_key' => $cellKey, 'page_no' => $pageNo, 'type' => 'text_line', 'ocr_text' => $cellVal, 'ocr_conf' => null, 'bbox_norm' => $cellBbox, 'words' => $cellWords];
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
     * @param  array<int, float>  $fallbackBox
     * @return array<string, mixed>|null
     */
    private function parseExportedOcrMarkdown(string $normalized, int $defaultPageNo, array $fallbackBox): ?array
    {
        $pattern = '/(?:\*\*([^\n]+?)\*\*\n)?<!-- ocr-field ([\w.-]+) -->\n((?:>[^\n]*(?:\n|$))+)/u';
        if (! preg_match_all($pattern, $normalized, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $title = preg_match('/^#\s+(.+)$/mu', $normalized, $tm) ? trim($this->cleanMarkdownText($tm[1])) : null;
        $metadata = ['code' => null, 'location' => null, 'surveyor' => null];
        $schemaFields = [];
        $fieldValues = [];
        $fieldBboxes = [];
        $seenIds = [];
        $total = max(1, count($matches));

        foreach ($matches as $idx => $m) {
            $rawHeading = trim($this->cleanMarkdownText((string) ($m[1] ?? '')));
            $rawKey = trim((string) $m[2]);
            $valText = trim((string) preg_replace('/^> ?/m', '', rtrim((string) $m[3], "\n")));
            $pno = preg_match('/^p(\d+)\./', $rawKey, $pm) ? max(1, (int) $pm[1]) : $defaultPageNo;

            $question = '';
            $label = $rawHeading !== '' ? $rawHeading : $rawKey;
            if (str_contains($label, '·')) {
                [$qPart, $lPart] = array_map('trim', explode('·', $label, 2));
                if ($qPart !== '' && $lPart !== '') {
                    $question = $qPart;
                    $label = $lPart;
                }
            }

            [$ftype, $verbatim, $pii] = $this->inferFieldMeta($label);
            if ($ftype === 'text_line' && (str_contains($valText, "\n") || mb_strlen($valText) > 120)) {
                $ftype = 'text_block';
            }

            $fid = $this->makeUniqueId($rawKey, $seenIds, 108);
            $bbox = $this->resolveFieldBboxNorm($idx, $idx, [], $total, $fallbackBox);

            $schemaFields[] = ['id' => $fid, 'page' => $pno, 'question' => $question, 'label' => $label, 'type' => $ftype, 'verbatim' => $verbatim || $ftype === 'text_block', 'pii' => $pii];
            $fieldValues[] = ['field_key' => $fid, 'page_no' => $pno, 'type' => $ftype, 'ocr_text' => $valText, 'ocr_conf' => null, 'bbox_norm' => $bbox, 'words' => []];
            $fieldBboxes[$fid] = $bbox;
            $this->captureMetadataHint($metadata, $label, $ftype, $valText);
        }

        return ['is_structured' => true, 'title' => $title, 'metadata' => $metadata, 'schema_fields' => $schemaFields, 'field_values' => $fieldValues, 'field_bboxes' => $fieldBboxes];
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function isMarkdownTableStart(array $lines, int $idx): bool
    {
        return isset($lines[$idx + 1])
            && $this->looksLikeMarkdownTableRow(trim($lines[$idx]))
            && $this->isMarkdownTableSeparator(trim($lines[$idx + 1]));
    }

    private function looksLikeMarkdownTableRow(string $line): bool
    {
        return str_contains($line, '|') && substr_count($line, '|') >= 2;
    }

    private function isMarkdownTableSeparator(string $line): bool
    {
        $trimmed = trim($line, "| \t");

        return str_contains($line, '-') && $trimmed !== '' && (bool) preg_match('/^[\-\:\|\s]+$/', $trimmed);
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
        if ($colCount !== 2 || count($matrix) > 30 || $this->isIndexHeader(trim((string) ($matrix[0][0] ?? '')))) {
            return false;
        }
        foreach (array_slice($matrix, 1) as $row) {
            $c0 = trim((string) ($row[0] ?? ''));
            if ($c0 !== '' && ! preg_match('/^\d+[\.\)]?$/', $c0)) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeKeyValueTableHeader(string $c0, string $c1): bool
    {
        return in_array($this->stripAccentsLower($c0), ['thong tin', 'chi tieu', 'hang muc', 'truong', 'muc', 'noi dung', 'cau hoi', 'stt'], true)
            && in_array($this->stripAccentsLower($c1), ['gia tri', 'noi dung', 'ket qua', 'tra loi', 'ghi chu', 'thong tin'], true);
    }

    private function isIndexHeader(string $header): bool
    {
        return in_array(trim($this->stripAccentsLower($header), ". \t#"), ['stt', 'tt', 'no', 'so tt', ''], true);
    }

    /**
     * @return array{num: int, heading: string, prompt: string}|null
     */
    private function matchQuestionLine(string $line, bool $allowBareNumbered = false): ?array
    {
        if (preg_match('/^(?:Câu|Cau|Question|Mục|Muc)\s+(\d{1,3})\s*[\.\:\)\-]?\s*(.*)$/iu', $line, $m)) {
            $prefix = mb_stripos($line, 'mục') === 0 || mb_stripos($line, 'muc') === 0 ? 'Mục' : 'Câu';

            return ['num' => (int) $m[1], 'heading' => "{$prefix} " . (int) $m[1], 'prompt' => trim((string) $m[2])];
        }

        if (preg_match('/^(\d{1,2})\s*[\.\)]\s+(.{3,})$/u', $line, $m)) {
            $num = (int) $m[1];
            $prompt = trim((string) $m[2]);
            if (($allowBareNumbered || $num === 1) && preg_match('/^\p{L}/u', $prompt)) {
                return ['num' => $num, 'heading' => "Câu {$num}", 'prompt' => $prompt];
            }
        }

        return null;
    }

    /**
     * @return array<int, array{label: string, checked: bool, is_other: bool, other_value: string}>
     */
    private function parseCheckboxItems(string $line): array
    {
        $clean = trim((string) preg_replace('/^[\-\*\•\>]\s*/u', '', trim($line)));
        if (! preg_match_all('/(☐|□|☑|☒|✓|✔|\[\s*[xX✓✔]?\s*\]|\(\s*[xX✓✔]?\s*\))/u', $clean, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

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
            $optText = trim($this->cleanMarkdownText(substr($clean, $startPos, max(0, $endPos - $startPos))), " \t;,");
            if ($optText === '') {
                continue;
            }

            $isChecked = in_array($marker, ['☑', '☒', '✓', '✔'], true) || (bool) preg_match('/^[\[\(]\s*[xX✓✔]\s*[\]\)]$/u', $marker);
            $isOther = false;
            $otherValue = '';
            if (preg_match('/^(?:khac|y kien khac|muc khac)\b/u', $this->stripAccentsLower($optText))) {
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

            if ($optText !== '') {
                $items[] = ['label' => $optText, 'checked' => $isChecked, 'is_other' => $isOther, 'other_value' => $otherValue];
            }
        }

        return $items;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function extractKeyValuePairs(string $line): array
    {
        $stripped = trim((string) preg_replace('/^[\-\*\•\+]\s+/u', '', trim($line)));
        if ($stripped === '' || ! str_contains($stripped, ':')) {
            return [];
        }

        $segments = preg_split('/(?:\t+|\s{3,})/u', $stripped) ?: [$stripped];
        if (count($segments) > 1) {
            $parsed = [];
            foreach ($segments as $seg) {
                $single = $this->extractSingleKeyValue(trim($seg));
                if ($single === null) {
                    $parsed = [];
                    break;
                }
                $parsed[] = $single;
            }
            if (! empty($parsed)) {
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
        if ($clean === '' || ! str_contains($clean, ':') || preg_match('/^https?:\/\//i', $clean) || preg_match('/^\d{1,2}:\d{2}\b/', $clean)) {
            return null;
        }
        if (! preg_match('/^(\p{L}[^:\n]{1,74}?)\s*:\s*(.*)$/u', $clean, $m)) {
            return null;
        }
        $label = trim($this->cleanMarkdownText($m[1]), " \t-•*");
        if ($label === '' || mb_strlen($label) < 2 || mb_strlen($label) > 75) {
            return null;
        }
        if (count(preg_split('/\s+/u', $label) ?: []) > 11 && ! str_contains($label, '?')) {
            return null;
        }

        return ['label' => $label, 'value' => $this->cleanBlankPlaceholder($this->cleanMarkdownText(trim((string) $m[2])))];
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function hasSubItemsNext(array $lines, int $nextIdx): bool
    {
        for ($k = $nextIdx; $k < min(count($lines), $nextIdx + 4); $k++) {
            $t = trim($lines[$k]);
            if ($t === '') {
                continue;
            }

            return ! empty($this->parseCheckboxItems($t))
                || (preg_match('/^[\-\*\•\+]\s+/u', $t) && ! empty($this->extractKeyValuePairs($t)));
        }

        return false;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function startsNewBlock(array $lines, int $idx): bool
    {
        $t = trim($lines[$idx]);
        if ($t === '' || $this->isMarkdownHorizontalRule($t) || preg_match('/^#{1,6}\s+/', $t) || preg_match('/<table\b/i', $t) || $this->isMarkdownTableStart($lines, $idx) || ! empty($this->parseCheckboxItems($t))) {
            return true;
        }
        $clean = $this->cleanMarkdownText($t);

        return $this->matchQuestionLine($clean, true) !== null || ! empty($this->extractKeyValuePairs($clean));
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

    private function extractAudienceHint(string $text): string
    {
        foreach (array_slice(explode("\n", $text), 0, 12) as $ln) {
            $clean = trim($this->cleanMarkdownText($ln));
            $low = $this->stripAccentsLower($clean);
            if ($clean !== '' && (str_starts_with($low, 'doi tuong') || (str_starts_with($clean, '(') && str_contains($low, 'danh cho')))) {
                return mb_substr(trim((string) preg_replace('/^[^:]+:\s*/u', '', $clean), "() \t"), 0, 200);
            }
        }

        return '';
    }

    private function stripAudienceLine(string $text): string
    {
        $out = [];
        foreach (explode("\n", $text) as $idx => $ln) {
            if ($idx < 12) {
                $clean = trim($this->cleanMarkdownText($ln));
                $low = $this->stripAccentsLower($clean);
                if (str_starts_with($low, 'doi tuong') || (str_starts_with($clean, '(') && str_contains($low, 'danh cho'))) {
                    continue;
                }
            }
            $out[] = $ln;
        }

        return implode("\n", $out);
    }

    private function stripPagePrefixFromId(string $id): string
    {
        $stripped = (string) preg_replace('/^p\d{2}\./', '', $id);

        return $stripped !== '' ? $stripped : $id;
    }

    private function cleanBlankPlaceholder(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $this->isPureBlankLine($trimmed)) {
            return '';
        }

        return trim((string) preg_replace('/[\s]*[.\x{2026}_]{3,}[\s]*$/u', '', $trimmed));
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
        $letters = (string) preg_replace('/[^\p{L}]/u', '', $line);

        return $len >= 6 && $len <= 140 && mb_strlen($letters) >= 4 && mb_strtoupper($letters, 'UTF-8') === $letters;
    }

    /**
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
            $utf16Cursor += $lnUtf16 + 1;
        }

        $byLine = [];
        $searchCursor = 0;
        $fullLen = mb_strlen($fullText, 'UTF-8');

        foreach ($pageWords as $word) {
            if (! is_array($word) || ! isset($word['text']) || trim((string) $word['text']) === '') {
                continue;
            }
            $wStartUtf16 = isset($word['start']) && is_numeric($word['start']) ? (int) $word['start'] : null;
            if ($wStartUtf16 === null) {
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
     * @param  array<int, array<int, array<string, mixed>>>  $wordsByLine
     * @param  array<int, float>  $fallbackBox
     * @return array<int, float>
     */
    private function resolveFieldBboxNorm(int $startLine, int $endLine, array $wordsByLine, int $totalLines, array $fallbackBox): array
    {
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

        return [
            round($x, 5),
            round($y, 5),
            round(max(0.05, min(1.0 - $x, $fw)), 5),
            round(max(0.02, min(1.0 - $y, max(0.025, $y1 - $y0))), 5),
        ];
    }

    /**
     * @param  array<int, array<int, array<string, mixed>>>  $wordsByLine
     * @return array<int, array<string, mixed>>
     */
    private function sliceFieldWords(string $cleanValue, int $startLine, int $endLine, array $wordsByLine): array
    {
        if ($cleanValue === '' || ! preg_match_all('/[^\W_]+/u', $cleanValue, $matches, PREG_OFFSET_CAPTURE)) {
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

        $out = [];
        $poolIdx = 0;
        $poolCount = count($pool);
        foreach ($matches[0] as [$tok, $byteOffset]) {
            $tokFold = mb_strtolower($this->normalizeText((string) $tok), 'UTF-8');
            for ($p = $poolIdx; $p < $poolCount; $p++) {
                $candText = mb_strtolower($this->normalizeText((string) ($pool[$p]['text'] ?? '')), 'UTF-8');
                if ($candText === $tokFold || trim($candText, ".,;:!?\"'()[]{}") === $tokFold) {
                    $copy = $pool[$p];
                    $copy['text'] = (string) $tok;
                    $copy['start'] = $this->utf16Length(substr($cleanValue, 0, (int) $byteOffset));
                    $out[] = $copy;
                    $poolIdx = $p + 1;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $words
     * @return array<int, float>|null
     */
    private function unionWordsNormBox(array $words): ?array
    {
        $x0 = $y0 = $x1 = $y1 = null;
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

        return [round($x0, 5), round($y0, 5), round(max(0.01, min(1.0 - $x0, $x1 - $x0)), 5), round(max(0.01, min(1.0 - $y0, $y1 - $y0)), 5)];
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

        return [$x, $y, max(0.005, min(1.0 - $x, $vals[2])), max(0.005, min(1.0 - $y, $vals[3]))];
    }

    private function utf16Length(string $s): int
    {
        return $s === '' ? 0 : intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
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
        $slug = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower(str_replace('-', '_', Str::slug($this->normalizeText($text), '_')))), '_');

        return $slug === '' ? $fallback : substr($slug, 0, max(4, $maxLen));
    }

    /**
     * @param  array<string, bool>  $seen
     */
    private function makeUniqueId(string $base, array &$seen, int $maxLen = 96): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9_.]+/', '_', strtolower($base)), '_.') ?: 'truong';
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
