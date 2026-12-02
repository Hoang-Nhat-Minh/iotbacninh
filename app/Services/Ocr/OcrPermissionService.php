<?php

namespace App\Services\Ocr;

use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrPiiViewer;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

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

    /**
     * Người dùng có được thao tác trên phiếu này không (chặn IDOR với danh sách chứa PII).
     */
    public function canAccessForm(?User $user, ?LabelOcrForm $form): bool
    {
        if ($form === null) {
            return true;
        }

        return ! $this->isRosterTemplate((string) $form->template_id) || $this->canViewPii($user);
    }

    public function scopeVisibleForms(Builder $query, ?User $user): Builder
    {
        if ($this->canViewPii($user)) {
            return $query;
        }

        $rosterTemplateIds = LabelOcrTemplate::query()
            ->where('kind', 'roster')
            ->pluck('template_id')
            ->all();

        return $query->where(function (Builder $q) use ($rosterTemplateIds): void {
            $q->where('template_id', 'not like', 'ds%');
            if (! empty($rosterTemplateIds)) {
                $q->whereNotIn('template_id', $rosterTemplateIds);
            }
        });
    }
}
