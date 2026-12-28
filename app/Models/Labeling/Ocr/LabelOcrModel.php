<?php

namespace App\Models\Labeling\Ocr;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabelOcrModel extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_models';

    protected $fillable = [
        'name',
        'kind',
        'provider',
        'config',
        'secret',
        'enabled',
        'fallback_model_id',
        'rate_limit_per_min',
        'created_by',
    ];

    protected $hidden = [
        'secret',
    ];

    protected $casts = [
        'config' => 'array',
        'secret' => 'encrypted',
        'enabled' => 'boolean',
        'rate_limit_per_min' => 'integer',
    ];

    /**
     * Chỉ hiển thị 4 ký tự cuối của API key trên giao diện quản trị.
     */
    public function getMaskedSecretAttribute(): ?string
    {
        $plain = $this->secret;
        if (! is_string($plain) || $plain === '') {
            return null;
        }

        $len = mb_strlen($plain);
        if ($len <= 4) {
            return str_repeat('•', $len);
        }

        return '••••' . mb_substr($plain, -4);
    }

    public function fallbackModel(): BelongsTo
    {
        return $this->belongsTo(self::class, 'fallback_model_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function defaults(): HasMany
    {
        return $this->hasMany(LabelOcrModelDefault::class, 'model_id');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(LabelOcrUsage::class, 'model_id');
    }
}
