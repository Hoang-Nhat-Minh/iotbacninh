<?php

namespace App\Models\Labeling\Ocr\Concerns;

use App\Support\UnicodeNormalizer;

trait NormalizesUnicodeAttributes
{
    public function setAttribute($key, $value)
    {
        if (is_string($value) && property_exists($this, 'nfcAttributes') && in_array($key, $this->nfcAttributes, true)) {
            $value = UnicodeNormalizer::nfc($value);
        }

        return parent::setAttribute($key, $value);
    }
}
