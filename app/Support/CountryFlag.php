<?php

namespace App\Support;

final class CountryFlag
{
    public static function emoji(?string $countryCode): ?string
    {
        $code = strtoupper(trim($countryCode ?? ''));
        if (! preg_match('/^[A-Z]{2}$/', $code)) {
            return null;
        }

        return mb_chr(127397 + ord($code[0]), 'UTF-8')
            .mb_chr(127397 + ord($code[1]), 'UTF-8');
    }
}
