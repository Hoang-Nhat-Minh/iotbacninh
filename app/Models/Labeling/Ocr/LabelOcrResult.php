<?php

namespace App\Models\Labeling\Ocr;

use App\Models\Labeling\Ocr\Concerns\NormalizesUnicodeAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrResult extends Model
{
    use HasFactory;
    use NormalizesUnicodeAttributes;

    protected $table = 'label_ocr_results';

    protected array $nfcAttributes = ['text'];

    protected $fillable = [
        'job_id',
        'field_id',
        'text',
        'conf',
        'words',
        'latency_ms',
    ];

    protected $casts = [
        'conf' => 'float',
        'words' => 'array',
        'latency_ms' => 'integer',
    ];

    public function job(): BelongsTo
    {
        return $this->belongsTo(LabelOcrJob::class, 'job_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(LabelOcrField::class, 'field_id');
    }
}
