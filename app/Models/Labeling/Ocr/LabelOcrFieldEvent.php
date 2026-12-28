<?php

namespace App\Models\Labeling\Ocr;

use App\Models\Labeling\Ocr\Concerns\NormalizesUnicodeAttributes;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrFieldEvent extends Model
{
    use HasFactory;
    use NormalizesUnicodeAttributes;

    public const UPDATED_AT = null;

    protected $table = 'label_ocr_field_events';

    protected array $nfcAttributes = ['old_value', 'new_value'];

    protected $fillable = [
        'field_id',
        'user_id',
        'action',
        'old_value',
        'new_value',
        'meta',
        'created_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function field(): BelongsTo
    {
        return $this->belongsTo(LabelOcrField::class, 'field_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
