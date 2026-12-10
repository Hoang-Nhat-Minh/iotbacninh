<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class OcrPageImageController extends Controller
{
    public function __construct(
        private readonly OcrServiceClient $client
    ) {}

    public function show(Request $request, LabelOcrForm $form, int $pageNo): Response
    {
        $page = LabelOcrPage::query()
            ->where('form_id', $form->id)
            ->where('page_no', $pageNo)
            ->firstOrFail();

        $variant = (string) $request->query('variant', 'aligned');
        $disk = Storage::disk('ocr');

        $path = $this->resolveDisplayImagePath($form, $page, $variant);
        if (! $this->isSafeDiskPath($disk, $path) || ! $disk->exists((string) $path)) {
            abort(404, 'Không tìm thấy ảnh trang phiếu.');
        }

        $bytes = $disk->get((string) $path);
        $mime = $this->detectMimeType((string) $path);

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function resolveDisplayImagePath(LabelOcrForm $form, LabelOcrPage $page, string $variant): ?string
    {
        if ($variant !== 'original') {
            $disk = Storage::disk('ocr');
            if ($this->isSafeDiskPath($disk, $page->aligned_path) && $disk->exists((string) $page->aligned_path)) {
                return $page->aligned_path;
            }
        }

        return $this->resolveOriginalImagePath($form, $page);
    }

    private function resolveOriginalImagePath(LabelOcrForm $form, LabelOcrPage $page): ?string
    {
        $disk = Storage::disk('ocr');
        $origPng = is_array($page->meta) && is_string($page->meta['original_png_path'] ?? null)
            ? $page->meta['original_png_path']
            : null;
        if ($this->isSafeDiskPath($disk, $origPng) && $disk->exists((string) $origPng)) {
            return $origPng;
        }

        $origPath = $page->original_path;
        $isOriginalPdf = is_string($origPath) && strtolower(pathinfo($origPath, PATHINFO_EXTENSION)) === 'pdf';

        if (! $isOriginalPdf && $this->isSafeDiskPath($disk, $origPath) && $disk->exists((string) $origPath)) {
            return $origPath;
        }

        if ($isOriginalPdf && $this->isSafeDiskPath($disk, $origPath) && $disk->exists((string) $origPath)) {
            try {
                $pngBytes = $this->client->renderPdfPage(
                    $disk->path((string) $origPath),
                    (int) $page->page_no,
                    basename((string) $origPath)
                );
                if ($pngBytes !== '') {
                    $renderedPath = "originals/{$form->id}/page_{$page->page_no}_{$page->id}.png";
                    $disk->put($renderedPath, $pngBytes);
                    $meta = is_array($page->meta) ? $page->meta : [];
                    $meta['original_png_path'] = $renderedPath;
                    $page->meta = $meta;
                    $page->save();

                    return $renderedPath;
                }
            } catch (OcrServiceException) {
                // Nếu ocr_service tạm bận, chuyển sang aligned_path bên dưới thay vì trả application/pdf cho <img>
            }
        }

        if ($this->isSafeDiskPath($disk, $page->aligned_path) && $disk->exists((string) $page->aligned_path)) {
            return $page->aligned_path;
        }

        return null;
    }

    private function isSafeDiskPath(mixed $disk, ?string $path): bool
    {
        if (! is_string($path) || $path === '' || str_contains($path, "\0")) {
            return false;
        }
        if (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return false;
        }
        if (preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', $path) === 1) {
            return false;
        }

        $rootReal = realpath($disk->path(''));
        if ($rootReal !== false && $disk->exists($path)) {
            $fileReal = realpath($disk->path($path));
            if ($fileReal === false) {
                return false;
            }
            $rootPrefix = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

            return str_starts_with($fileReal, $rootPrefix);
        }

        return true;
    }

    private function detectMimeType(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            default => 'image/png',
        };
    }
}
