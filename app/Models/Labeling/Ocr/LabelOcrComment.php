<?php

namespace App\Models\Labeling\Ocr;

use App\Models\Labeling\Ocr\Concerns\NormalizesUnicodeAttributes;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LabelOcrComment extends Model
{
    use HasFactory;
    use NormalizesUnicodeAttributes;

    protected $table = 'label_ocr_comments';

    protected array $nfcAttributes = ['body'];

    protected $fillable = [
        'mark_id',
        'user_id',
        'body',
    ];

    public function mark(): BelongsTo
    {
        return $this->belongsTo(LabelOcrMark::class, 'mark_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
