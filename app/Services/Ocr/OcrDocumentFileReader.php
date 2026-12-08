<?php

namespace App\Services\Ocr;

use App\Support\UnicodeNormalizer;
use DOMDocument;
use DOMElement;
use DOMNode;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * Xác thực tệp đầu vào (.docx, .md, .pdf) và chuyển đổi tài liệu Word/HTML sang văn bản Markdown chuẩn.
 */
class OcrDocumentFileReader
{
    private const MAX_FILE_BYTES = 20971520; // 20 MB

    private const MAX_DOCX_ENTRIES = 2500;

    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const W14_NS = 'http://schemas.microsoft.com/office/word/2010/wordml';

    public function isValidUtf8MarkdownContent(string $content): bool
    {
        $len = strlen($content);
        if ($len <= 0 || $len > self::MAX_FILE_BYTES) {
            return false;
        }
        if (str_contains(substr($content, 0, 8192), "\0")) {
            return false;
        }

        return mb_check_encoding($content, 'UTF-8') && trim($content) !== '';
    }

    public function isValidPdfFile(string $filePath): bool
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return false;
        }
        $size = @filesize($filePath);
        if ($size === false || $size <= 0 || $size > self::MAX_FILE_BYTES) {
            return false;
        }
        $head = @file_get_contents($filePath, false, null, 0, 1024);

        return is_string($head) && str_contains($head, '%PDF-');
    }

    public function isValidDocxArchive(string $filePath): bool
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            return false;
        }
        $size = @filesize($filePath);
        if ($size === false || $size <= 0 || $size > self::MAX_FILE_BYTES) {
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
            if (! is_array($stat) || (int) ($stat['size'] ?? 0) <= 0 || (int) ($stat['size'] ?? 0) > self::MAX_FILE_BYTES) {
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
            $upper = strtoupper($head);

            return ! str_contains($upper, '<!DOCTYPE') && ! str_contains($upper, '<!ENTITY');
        } finally {
            $zip->close();
        }
    }

    /**
     * Đọc `word/document.xml` của file `.docx` thành chuỗi Markdown chuẩn hóa
     * (giữ ngắt trang `\f`, checkbox `☐`/`☒` và bảng Markdown `| ... |`).
     */
    public function docxToMarkdown(string $filePath): string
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

        $body = $dom->getElementsByTagNameNS(self::W_NS, 'body')->item(0);
        if (! $body instanceof DOMElement) {
            throw new OcrServiceException('Tệp .docx không có phần thân tài liệu.', 422);
        }

        $lines = [];
        $titlePromoted = false;

        foreach ($this->collectDocxBodyElements($body) as $child) {
            if ($child->localName === 'p') {
                if ($this->docxNodeHasPageBreakBefore($child)) {
                    $lines[] = "\f";
                }
                $rawText = $this->extractDocxParagraphText($child);
                foreach (preg_split('/\R/u', $rawText) ?: [] as $rawLine) {
                    $line = trim(UnicodeNormalizer::nfc($rawLine) ?? $rawLine);
                    if ($line === '') {
                        continue;
                    }
                    if (! $titlePromoted && $this->shouldPromoteFirstDocxTitle($line)) {
                        $lines[] = '# ' . $line;
                        $titlePromoted = true;
                    } else {
                        $lines[] = $line;
                    }
                }
                if ($this->docxNodeHasPageBreakAfter($child)) {
                    $lines[] = "\f";
                }
            } elseif ($child->localName === 'tbl') {
                $matrix = $this->extractDocxTableMatrix($child);
                if (count($matrix) >= 2 && max(array_map('count', $matrix)) >= 2) {
                    $colCount = max(array_map('count', $matrix));
                    $lines[] = '';
                    foreach ($matrix as $rIdx => $row) {
                        $padded = [];
                        for ($c = 0; $c < $colCount; $c++) {
                            $cell = str_replace('|', '/', trim((string) ($row[$c] ?? '')));
                            $padded[] = $cell;
                        }
                        $lines[] = '| ' . implode(' | ', $padded) . ' |';
                        if ($rIdx === 0) {
                            $lines[] = '| ' . implode(' | ', array_fill(0, $colCount, '---')) . ' |';
                        }
                    }
                    $lines[] = '';
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function parseHtmlTableMatrix(string $html): array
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
                $text = preg_replace('/\s+/u', ' ', $cell->textContent) ?? $cell->textContent;
                $row[] = trim(UnicodeNormalizer::nfc($text) ?? $text);
            }
            if (array_filter($row, static fn ($c) => $c !== '')) {
                $matrix[] = $row;
            }
        }

        return $matrix;
    }

    /**
     * Tách Markdown thành từng trang nếu có dấu ngắt trang (`\f`, `<!-- page N -->`, hoặc `# Trang N`).
     *
     * @return array<int, string>
     */
    public function splitMarkdownPages(string $normalized): array
    {
        if (str_contains($normalized, "\f")) {
            $parts = array_values(array_filter(array_map('trim', explode("\f", $normalized)), static fn ($p) => $p !== ''));

            return ! empty($parts) ? $parts : [$normalized];
        }

        if (preg_match('/<!--\s*page\s+\d+\s*-->/i', $normalized)) {
            $parts = array_values(array_filter(
                array_map('trim', preg_split('/<!--\s*page\s+\d+\s*-->/i', $normalized) ?: []),
                static fn ($p) => $p !== ''
            ));

            return ! empty($parts) ? $parts : [$normalized];
        }

        if (preg_match_all('/^#{1,3}\s*(?:Trang|Page)\s+\d+\b.*$/im', $normalized) >= 2) {
            $parts = array_values(array_filter(
                array_map('trim', preg_split('/(?=^#{1,3}\s*(?:Trang|Page)\s+\d+\b)/im', $normalized) ?: []),
                static fn ($p) => $p !== ''
            ));

            return ! empty($parts) ? $parts : [$normalized];
        }

        return [$normalized];
    }

    private function shouldPromoteFirstDocxTitle(string $line): bool
    {
        if (mb_strlen($line) < 5 || str_contains($line, ':') || preg_match('/^[.\x{2026}_\-\s]{3,}$/u', $line)) {
            return false;
        }
        $low = strtolower(Str::ascii($line));
        if (str_contains($low, 'doi tuong') || str_contains($low, 'ma phieu')) {
            return false;
        }
        if (preg_match('/^(?:cau|question|muc)\s+\d+/i', $low) || preg_match('/^\d{1,2}\s*[\.\)]\s+/', $line)) {
            return false;
        }

        return ! preg_match('/[☐□☑☒✓✔]|\[[\sxX]?\]/u', $line);
    }

    /**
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
                        $txt = trim(UnicodeNormalizer::nfc($this->extractDocxParagraphText($sub)) ?? '');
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
}
