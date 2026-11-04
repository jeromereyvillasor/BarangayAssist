<?php

namespace App\Support;

/**
 * Philippine mobile numbers, stored and compared in the 11-digit local
 * form 09XXXXXXXXX. Accepts common ways residents type them:
 * "0917 123 4567", "0917-123-4567", "+63 917 123 4567", "639171234567".
 */
final class PhoneNumber
{
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/[\s\-().]/', '', trim($value)) ?? '';

        if (str_starts_with($digits, '+63')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '63') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        } elseif (str_starts_with($digits, '9') && strlen($digits) === 10) {
            $digits = '0'.$digits;
        }

        return preg_match('/^09\d{9}$/', $digits) === 1 ? $digits : null;
    }
}
