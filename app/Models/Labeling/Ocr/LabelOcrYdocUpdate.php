<?php

namespace App\Models\Labeling\Ocr;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrYdocUpdate extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'label_ocr_ydoc_updates';

    protected $fillable = [
        'form_id',
        'seq',
        'update',
        'created_at',
    ];

    protected $casts = [
        'seq' => 'integer',
        'created_at' => 'datetime',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(LabelOcrForm::class, 'form_id');
    }
}
