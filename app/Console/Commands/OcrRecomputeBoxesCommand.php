<?php

namespace App\Console\Commands;

use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Services\Ocr\OcrBoxRecomputeService;
use App\Services\Ocr\OcrServiceException;
use Illuminate\Console\Command;

class OcrRecomputeBoxesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'ocr:recompute-boxes
        {--form=* : Chỉ chạy cho các phiếu có ID này (mặc định: mọi phiếu)}
        {--dry-run : Chỉ đếm, không lưu gì}
        {--update-text : Trường chưa ai sửa/duyệt mà chữ chia lại khác chữ đã lưu thì thay cả chữ}';

    /**
     * @var string
     */
    protected $description = 'Dựng lại khung chữ của các trang đã OCR bằng LlamaParse từ dữ liệu thô đã lưu (không tốn lượt LlamaParse, không đổi nội dung)';

    public function handle(OcrBoxRecomputeService $recompute): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $updateText = (bool) $this->option('update-text');

        try {
            if (! $recompute->serviceSupportsReuse()) {
                $this->error('Dịch vụ OCR chưa hỗ trợ dựng lại khung từ dữ liệu thô. Cập nhật dịch vụ OCR trước rồi chạy lại.');

                return self::FAILURE;
            }
        } catch (OcrServiceException $e) {
            $this->error('Không kết nối được dịch vụ OCR: ' . $e->getMessage());

            return self::FAILURE;
        }

        $formIds = array_values(array_filter(array_map('intval', (array) $this->option('form'))));
        $query = LabelOcrForm::query()->with('pages')->orderBy('id');
        if ($formIds !== []) {
            $query->whereIn('id', $formIds);
        }

        $totals = ['ok' => 0, 'no_raw' => 0, 'skipped' => 0, 'error' => 0, 'updated' => 0, 'text_updated' => 0, 'text_changed' => 0];
        $missing = [];

        foreach ($query->lazy(50) as $form) {
            foreach ($form->pages->sortBy('page_no') as $page) {
                $label = "Phiếu #{$form->id} trang {$page->page_no}";
                try {
                    $stats = $recompute->recomputePage($form, $page, $dryRun, $updateText);
                } catch (OcrServiceException $e) {
                    if (($e->details['abort'] ?? false) === true) {
                        $this->error("{$label}: {$e->getMessage()}");

                        return self::FAILURE;
                    }
                    $totals['error']++;
                    $this->warn("{$label}: lỗi — {$e->getMessage()}");

                    continue;
                }

                $totals[$stats['status']] = ($totals[$stats['status']] ?? 0) + 1;
                $totals['updated'] += $stats['updated'];
                $totals['text_changed'] += $stats['text_changed'];
                $totals['text_updated'] += $stats['text_updated'];

                if ($stats['status'] === 'ok') {
                    $note = $stats['text_updated'] > 0 ? ", thay chữ {$stats['text_updated']} trường chưa ai sửa" : '';
                    if ($stats['text_changed'] > 0) {
                        $note .= ", {$stats['text_changed']} trường có chữ khác lần OCR đó nên giữ nguyên"
                            . ($updateText ? ' (đã có người sửa/duyệt)' : ' (thêm --update-text để thay chữ trường chưa ai sửa)');
                    }
                    $this->line("{$label}: cập nhật khung {$stats['updated']} trường{$note}.");
                } elseif ($stats['status'] === 'no_raw') {
                    $missing[] = $label;
                    $this->warn("{$label}: {$stats['message']}");
                } elseif ($this->output->isVerbose()) {
                    $this->line("{$label}: bỏ qua — {$stats['message']}");
                }
            }
        }

        $this->newLine();
        $this->info(($dryRun ? '[Chạy thử, chưa lưu] ' : '') . sprintf(
            'Xong: %d trang dựng lại được (%d trường đổi khung, %d trường thay chữ), %d trang không còn dữ liệu thô, %d trang bỏ qua, %d trang lỗi.',
            $totals['ok'],
            $totals['updated'],
            $totals['text_updated'],
            $totals['no_raw'],
            $totals['skipped'],
            $totals['error']
        ));
        if ($missing !== []) {
            $this->line('Các trang không còn dữ liệu thô cần bấm "OCR lại trang" (tốn 1 lượt LlamaParse mỗi trang).');
        }

        return $totals['error'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
