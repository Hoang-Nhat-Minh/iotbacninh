<?php

namespace App\Models\Labeling\Ocr;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabelOcrJob extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_jobs';

    protected $fillable = [
        'model_id',
        'scope',
        'target_ids',
        'status',
        'progress',
        'error',
        'created_by',
    ];

    protected $casts = [
        'target_ids' => 'array',
        'progress' => 'integer',
    ];

    public function model(): BelongsTo
    {
        return $this->belongsTo(LabelOcrModel::class, 'model_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function results(): HasMany
    {
        return $this->hasMany(LabelOcrResult::class, 'job_id');
    }
}
