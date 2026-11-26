<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrTemplate;
use Illuminate\Support\Facades\DB;

class OcrTemplateVersionService
{
    public function save(LabelOcrTemplate $template, array $changes, bool $newVersion): LabelOcrTemplate
    {
        return DB::transaction(function () use ($template, $changes, $newVersion) {
            $latest = LabelOcrTemplate::where('template_id', $template->template_id)->latest('id')->lockForUpdate()->firstOrFail();
            abort_unless($latest->is($template) && $latest->schema === $template->schema, 409, 'Mẫu đã thay đổi. Hãy mở lại phiên bản mới nhất.');
            if ($newVersion || $latest->forms()->where('template_version', $latest->version)->exists()) {
                $latest = $latest->replicate();
                $latest->version = 'v'.($template->id + 1).'-'.now()->format('YmdHis');
            }
            $changes['schema']['version'] = $latest->version;
            $changes['schema']['custom_edited'] = true;
            $latest->fill($changes)->save();

            return $latest;
        });
    }
}
