<?php

namespace App\Support;

class UnicodeNormalizer
{
    /**
     * Chuẩn hóa chuỗi UTF-8 về dạng dựng sẵn NFC (Form C) để khớp tiếng Việt chính xác.
     */
    public static function nfc(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($value, \Normalizer::FORM_C);
            if ($normalized !== false) {
                return $normalized;
            }
        }

        return $value;
    }
}
