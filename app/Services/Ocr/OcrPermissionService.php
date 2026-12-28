<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;

class OcrPermissionService
{
    public function canManageModels(?User $user): bool
    {
        return $user?->isAdmin() ?? false;
    }

    public function canSyncTemplates(?User $user): bool
    {
        return $user?->isAdmin() ?? false;
    }

    public function canApprove(?User $user): bool
    {
        return $user?->isAdmin() ?? false;
    }

    /** @var array<string, bool> */
    private array $rosterKindCache = [];

    public function isRosterTemplate(string $templateId, ?string $kind = null): bool
    {
        if ($kind === 'roster') {
            return true;
        }

        if (str_starts_with(strtolower($templateId), 'ds')) {
            return true;
        }

        // Khi không truyền kind: tra DB để không bỏ sót loại phiếu tuỳ biến kind=roster nhưng mã không bắt đầu bằng "ds"
        if ($kind === null && $templateId !== '' && ! in_array($templateId, ['auto', 'freeform'], true)) {
            if (! array_key_exists($templateId, $this->rosterKindCache)) {
                $this->rosterKindCache[$templateId] = LabelOcrTemplate::query()
                    ->where('template_id', $templateId)
                    ->where('kind', 'roster')
                    ->exists();
            }

            return $this->rosterKindCache[$templateId];
        }

        return false;
    }
}
