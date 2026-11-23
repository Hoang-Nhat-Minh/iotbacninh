<?php

namespace App\Models\Labeling\Ocr;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrPage extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_pages';

    protected $fillable = [
        'form_id',
        'page_no',
        'original_path',
        'aligned_path',
        'align_score',
        'status',
        'needs_assignment',
        'meta',
    ];

    protected $casts = [
        'page_no' => 'integer',
        'align_score' => 'float',
        'needs_assignment' => 'boolean',
        'meta' => 'array',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(LabelOcrForm::class, 'form_id');
    }
}
