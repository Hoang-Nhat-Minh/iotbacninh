<?php

namespace App\Models\Labeling\Ocr;

use App\Models\Labeling\Ocr\Concerns\NormalizesUnicodeAttributes;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabelOcrForm extends Model
{
    use HasFactory;
    use NormalizesUnicodeAttributes;

    protected $table = 'label_ocr_forms';

    protected array $nfcAttributes = ['code', 'location', 'surveyor'];

    protected $fillable = [
        'batch_id',
        'template_id',
        'template_version',
        'code',
        'linked_form_id',
        'status',
        'location',
        'surveyor',
        'meta',
        'created_by',
    ];

    protected $casts = [
        'meta' => 'array',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(LabelOcrBatch::class, 'batch_id');
    }

    public function linkedForm(): BelongsTo
    {
        return $this->belongsTo(self::class, 'linked_form_id');
    }

    public function linkedChildren(): HasMany
    {
        return $this->hasMany(self::class, 'linked_form_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function pages(): HasMany
    {
        return $this->hasMany(LabelOcrPage::class, 'form_id')->orderBy('page_no');
    }

    public function fields(): HasMany
    {
        return $this->hasMany(LabelOcrField::class, 'form_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(LabelOcrMark::class, 'form_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(LabelOcrSnapshot::class, 'form_id');
    }

    public function ydocUpdates(): HasMany
    {
        return $this->hasMany(LabelOcrYdocUpdate::class, 'form_id');
    }
}
