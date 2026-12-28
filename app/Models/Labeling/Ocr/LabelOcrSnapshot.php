<?php

namespace App\Models\Labeling\Ocr;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrSnapshot extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_snapshots';

    protected $fillable = [
        'form_id',
        'version',
        'data',
        'created_by',
    ];

    protected $casts = [
        'version' => 'integer',
        'data' => 'array',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(LabelOcrForm::class, 'form_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
