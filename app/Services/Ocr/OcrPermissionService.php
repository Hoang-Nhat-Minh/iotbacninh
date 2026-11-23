<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrPiiViewer;
use App\Models\User;

class OcrPermissionService
{
    public function canViewPii(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if (! $user->isManager()) {
            return false;
        }

        return LabelOcrPiiViewer::query()
            ->where('user_id', $user->id)
            ->exists();
    }

    public function canManageModels(?User $user): bool
    {
        return $user?->isAdmin() ?? false;
    }

    public function canSyncTemplates(?User $user): bool
    {
        return $user?->isAdmin() ?? false;
    }

    public function isRosterTemplate(string $templateId, ?string $kind = null): bool
    {
        if ($kind === 'roster') {
            return true;
        }

        return str_starts_with(strtolower($templateId), 'ds');
    }
}
