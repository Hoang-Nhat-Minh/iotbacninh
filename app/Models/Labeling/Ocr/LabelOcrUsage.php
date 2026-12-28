<?php

namespace App\Models\Labeling\Ocr;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrUsage extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_usage';

    protected $fillable = [
        'model_id',
        'day',
        'calls',
        'images',
    ];

    protected $casts = [
        'day' => 'date',
        'calls' => 'integer',
        'images' => 'integer',
    ];

    public function model(): BelongsTo
    {
        return $this->belongsTo(LabelOcrModel::class, 'model_id');
    }
}
