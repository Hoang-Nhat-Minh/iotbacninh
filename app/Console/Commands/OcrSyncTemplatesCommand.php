<?php

namespace App\Console\Commands;

use App\Services\Ocr\OcrServiceException;
use App\Services\Ocr\OcrTemplateSyncService;
use Illuminate\Console\Command;

class OcrSyncTemplatesCommand extends Command
{
    /**
     * Tên và chữ ký của artisan command.
     *
     * @var string
     */
    protected $signature = 'ocr:sync-templates';

    /**
     * Mô tả command.
     *
     * @var string
     */
    protected $description = 'Đồng bộ danh sách mẫu phiếu OCR và schema từ dịch vụ Python ocr_service vào cơ sở dữ liệu';

    /**
     * Thực thi command.
     */
    public function handle(OcrTemplateSyncService $syncService): int
    {
        $this->info('Đang đồng bộ danh sách mẫu phiếu từ dịch vụ OCR...');

        try {
            $stats = $syncService->sync();
        } catch (OcrServiceException $e) {
            $this->error('Đồng bộ mẫu phiếu thất bại: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("Hoàn tất đồng bộ {$stats['total']} mẫu (thêm mới: {$stats['created']}, cập nhật: {$stats['updated']}).");

        return self::SUCCESS;
    }
}
