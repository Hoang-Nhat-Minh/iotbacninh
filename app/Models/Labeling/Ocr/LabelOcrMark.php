<?php

namespace App\Models\Labeling\Ocr;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabelOcrMark extends Model
{
    use HasFactory;

    protected $table = 'label_ocr_marks';

    protected $fillable = [
        'form_id',
        'field_id',
        'char_range',
        'bbox',
        'color',
        'created_by',
        'resolved_at',
    ];

    protected $casts = [
        'char_range' => 'array',
        'bbox' => 'array',
        'resolved_at' => 'datetime',
    ];

    public function form(): BelongsTo
    {
        return $this->belongsTo(LabelOcrForm::class, 'form_id');
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(LabelOcrField::class, 'field_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(LabelOcrComment::class, 'mark_id');
    }
}
