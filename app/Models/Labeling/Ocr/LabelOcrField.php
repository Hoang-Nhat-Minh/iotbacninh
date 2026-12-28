<?php

namespace App\Models\Labeling\Ocr;

use App\Models\Labeling\Ocr\Concerns\NormalizesUnicodeAttributes;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabelOcrField extends Model
{
    use HasFactory;
    use NormalizesUnicodeAttributes;

    protected $table = 'label_ocr_fields';

    protected array $nfcAttributes = ['value', 'ocr_text'];

    protected $fillable = [
        'form_id',
        'field_key',
        'page_no',
        'value',
        'value_delta',
        'ocr_text',
        'ocr_conf',
        'words',
        'ink_ratios',
        'ocr_model_id',
        'status',
        'reviewed_by',
        'reviewed_at',
    ];

    protected $casts = [
        'page_no' => 'integer',
        'value_delta' => 'array',
        'ocr_conf' => 'float',
        'words' => 'array',
        'ink_ratios' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(LabelOcrForm::class, 'form_id');
    }

    public function ocrModel(): BelongsTo
    {
        return $this->belongsTo(LabelOcrModel::class, 'ocr_model_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(LabelOcrFieldEvent::class, 'field_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(LabelOcrMark::class, 'field_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(LabelOcrResult::class, 'field_id');
    }
}
