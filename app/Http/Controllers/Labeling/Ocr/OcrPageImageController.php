<?php

namespace App\Http\Controllers\Labeling\Ocr;

use App\Http\Controllers\Controller;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrPage;
use App\Services\Ocr\OcrFormStatusService;
use App\Services\Ocr\OcrPermissionService;
use App\Services\Ocr\OcrServiceClient;
use App\Services\Ocr\OcrServiceException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class OcrPageImageController extends Controller
{
    public function __construct(
        private readonly OcrPermissionService $permissions,
        private readonly OcrFormStatusService $statusService,
        private readonly OcrServiceClient $client
    ) {}

    public function show(Request $request, LabelOcrForm $form, int $pageNo): Response
    {
        $user = Auth::user();
        $canViewPii = $this->permissions->canViewPii($user);

        if ($this->permissions->isRosterTemplate($form->template_id) && ! $canViewPii) {
            abort(403, 'Bạn không có quyền xem hình ảnh danh sách chứa thông tin cá nhân.');
        }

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

        if (! $canViewPii && str_starts_with($mime, 'image/')) {
            $redacted = $this->redactPiiRegionsIfNeeded($bytes, $form, $page, $pageNo);
            if ($redacted !== null) {
                $bytes = $redacted;
                $mime = 'image/png';
            }
        }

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

    private function redactPiiRegionsIfNeeded(string $bytes, LabelOcrForm $form, LabelOcrPage $page, int $pageNo): ?string
    {
        $template = $this->statusService->getTemplateForForm($form);
        $pageBboxes = is_array($page->meta['field_bboxes'] ?? null) ? $page->meta['field_bboxes'] : [];

        $piiDescriptors = [];
        if ($template !== null && is_array($template->schema)) {
            foreach (($template->schema['fields'] ?? []) as $field) {
                if (! is_array($field)) {
                    continue;
                }
                $fid = (string) ($field['id'] ?? '');
                $isPii = ! empty($field['pii'])
                    || ($fid !== '' && $this->statusService->isFieldPii($template, $fid, $form->template_id));
                if (! $isPii) {
                    continue;
                }

                $norm = $fid !== '' ? ($pageBboxes[$fid] ?? null) : null;
                $hasNorm = is_array($norm) && count($norm) === 4 && (float) $norm[2] > 0 && (float) $norm[3] > 0;
                $onThisPage = (int) ($field['page'] ?? 1) === $pageNo;
                $hasTplBox = $onThisPage && is_array($field['bbox'] ?? null) && count($field['bbox']) === 4;
                if ($onThisPage && ! $hasNorm && ! $hasTplBox) {
                    abort(503, 'Thiếu tọa độ che dữ liệu cá nhân.');
                }
                if ($hasNorm || $hasTplBox) {
                    $piiDescriptors[] = [
                        'norm' => $hasNorm ? array_map('floatval', array_values($norm)) : null,
                        'bbox' => $hasTplBox ? array_map('floatval', array_values($field['bbox'])) : null,
                    ];
                }
            }
        }

        if (empty($piiDescriptors)) {
            return null;
        }

        // Fail-closed: nếu trang có trường PII cần che mà GD lỗi hoặc không đọc được ảnh -> chặn phục vụ ảnh gốc
        if (! function_exists('imagecreatefromstring')) {
            abort(503, 'Không thể che vùng dữ liệu cá nhân trên hình ảnh.');
        }

        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            abort(503, 'Không thể che vùng dữ liệu cá nhân trên hình ảnh.');
        }

        $imgW = max(1, imagesx($img));
        $imgH = max(1, imagesy($img));
        $tplSize = $template->schema['page_size_px'] ?? [1654, 2339];
        $tplW = max(1.0, (float) ($tplSize[0] ?? 1654));
        $tplH = max(1.0, (float) ($tplSize[1] ?? 2339));

        $boxes = [];
        foreach ($piiDescriptors as $desc) {
            if ($desc['norm'] !== null) {
                $n = $desc['norm'];
                $boxes[] = [
                    (int) floor($n[0] * $imgW),
                    (int) floor($n[1] * $imgH),
                    (int) ceil($n[2] * $imgW),
                    (int) ceil($n[3] * $imgH),
                ];
            } elseif ($desc['bbox'] !== null) {
                [$bx, $by, $bw, $bh] = $desc['bbox'];
                $boxes[] = [
                    (int) floor(($bx / $tplW) * $imgW),
                    (int) floor(($by / $tplH) * $imgH),
                    (int) ceil(($bw / $tplW) * $imgW),
                    (int) ceil(($bh / $tplH) * $imgH),
                ];
            }
        }

        $maskColor = imagecolorallocate($img, 30, 41, 59);
        foreach ($boxes as $bbox) {
            [$x, $y, $w, $h] = $bbox;
            abort_if($w <= 0 || $h <= 0 || $x < 0 || $y < 0 || $x >= $imgW || $y >= $imgH,
                503, 'Tọa độ che dữ liệu cá nhân không hợp lệ.');
            imagefilledrectangle($img, $x, $y, $x + $w, $y + $h, $maskColor);
        }

        ob_start();
        imagepng($img);
        $out = ob_get_clean();
        imagedestroy($img);

        if (! is_string($out) || $out === '') {
            abort(503, 'Không thể che vùng dữ liệu cá nhân trên hình ảnh.');
        }

        return $out;
    }
}
