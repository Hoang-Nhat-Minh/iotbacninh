<?php

namespace App\Models\Labeling\Ocr;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrModelDefault extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_model_defaults';

    protected $fillable = [
        'template_id',
        'field_type',
        'model_id',
    ];

    public function model(): BelongsTo
    {
        return $this->belongsTo(LabelOcrModel::class, 'model_id');
    }
}
