<?php

namespace App\Models\Labeling\Ocr;

use App\Models\Labeling\Ocr\Concerns\NormalizesUnicodeAttributes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabelOcrTemplate extends Model
{
    use HasFactory;
    use NormalizesUnicodeAttributes;

    protected $table = 'label_ocr_templates';

    protected array $nfcAttributes = ['title', 'audience'];

    protected $fillable = [
        'template_id',
        'version',
        'kind',
        'title',
        'audience',
        'pages',
        'schema',
        'synced_at',
    ];

    protected $casts = [
        'pages' => 'integer',
        'schema' => 'array',
        'synced_at' => 'datetime',
    ];

    public function forms(): HasMany
    {
        return $this->hasMany(LabelOcrForm::class, 'template_id', 'template_id');
    }

    public function modelDefaults(): HasMany
    {
        return $this->hasMany(LabelOcrModelDefault::class, 'template_id', 'template_id');
    }
}
