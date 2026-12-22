<?php

namespace App\Support;

final class Iban
{
    // Country lengths from the ISO 13616 registry (https://clients.iban.com/registry).
    private const LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28,
        'BA' => 20, 'BE' => 16, 'BG' => 22, 'BH' => 22, 'BI' => 27,
        'BR' => 29, 'BY' => 28, 'CH' => 21, 'CR' => 22, 'CY' => 28,
        'CZ' => 24, 'DE' => 22, 'DJ' => 27, 'DK' => 18, 'DO' => 28,
        'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18, 'FK' => 18,
        'FO' => 18, 'FR' => 27, 'GB' => 22, 'GE' => 22, 'GI' => 23,
        'GL' => 18, 'GR' => 27, 'GT' => 28, 'HN' => 28, 'HR' => 21,
        'HU' => 28, 'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26,
        'IT' => 27, 'JO' => 30, 'KW' => 30, 'KZ' => 20, 'LB' => 28,
        'LC' => 32, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21,
        'LY' => 25, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19,
        'MN' => 20, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NI' => 28,
        'NL' => 18, 'NO' => 15, 'OM' => 23, 'PK' => 24, 'PL' => 28,
        'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22,
        'RU' => 33, 'SA' => 24, 'SC' => 31, 'SD' => 18, 'SE' => 24,
        'SI' => 19, 'SK' => 24, 'SM' => 27, 'SO' => 23, 'ST' => 25,
        'SV' => 28, 'TL' => 23, 'TN' => 24, 'TR' => 26, 'UA' => 29,
        'VA' => 22, 'VG' => 24, 'XK' => 20, 'YE' => 30,
    ];

    public static function normalize(?string $value): ?string
    {
        $normalized = strtoupper(preg_replace('/\s+/u', '', $value ?? '') ?? ($value ?? ''));

        return $normalized === '' ? null : $normalized;
    }

    public static function isValid(?string $value): bool
    {
        $iban = self::normalize($value);

        if ($iban === null || ! preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D', $iban)) {
            return false;
        }

        $country = substr($iban, 0, 2);

        if (strlen($iban) !== (self::LENGTHS[$country] ?? 0)) {
            return false;
        }

        if ($country === 'ES' && ! preg_match('/^ES[0-9]{22}$/D', $iban)) {
            return false;
        }

        // The international check digits are in the range 02–98.
        if ((int) substr($iban, 2, 2) < 2 || (int) substr($iban, 2, 2) > 98) {
            return false;
        }

        $remainder = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            $code = ord($character);
            $remainder = $code >= 65
                ? ($remainder * 100 + $code - 55) % 97
                : ($remainder * 10 + $code - 48) % 97;
        }

        return $remainder === 1;
    }

    public static function display(?string $value): ?string
    {
        if (! self::isValid($value)) {
            return $value;
        }

        return implode(' ', str_split(self::normalize($value), 4));
    }

    public static function accepts(?string $value, ?string $original = null): bool
    {
        $normalized = self::normalize($value);

        return $normalized === null
            || self::isValid($value)
            || ($original !== null && $normalized === self::normalize($original));
    }

    public static function forStorage(?string $value, ?string $original = null): ?string
    {
        $normalized = self::normalize($value);

        // Do not rewrite an unchanged legacy invalid value when editing other data.
        if ($normalized !== null && ! self::isValid($value) && $original !== null && $normalized === self::normalize($original)) {
            return $original;
        }

        return $normalized;
    }
}
