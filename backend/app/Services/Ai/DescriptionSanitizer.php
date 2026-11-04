<?php

namespace App\Services\Ai;

/**
 * Prepares a concern description for an AI provider (D8): removes email
 * addresses and phone numbers, then limits the length.
 *
 * Names written inside a description cannot be removed reliably; that
 * remaining risk is why external processing needs LGU/DPO approval.
 */
class DescriptionSanitizer
{
    public const EMAIL_PLACEHOLDER = '[email removed]';

    public const PHONE_PLACEHOLDER = '[phone removed]';

    private const EMAIL_PATTERN = '/[A-Z0-9._%+\-]+@[A-Z0-9\-]+(?:\.[A-Z0-9\-]+)+/i';

    // A run of digits with optional spaces, dots, dashes, or brackets, optionally starting with "+".
    private const PHONE_CANDIDATE_PATTERN = '/(?<![\w+])\+?\(?\d[\d\s().\-]{5,}\d(?!\w)/';

    // Local numbers such as 288-1234.
    private const LOCAL_NUMBER_PATTERN = '/(?<![\w\-])\d{3}-\d{4}(?![\w\-])/';

    public function sanitize(string $description): string
    {
        $text = preg_replace(self::EMAIL_PATTERN, self::EMAIL_PLACEHOLDER, $description) ?? '';

        // Mobile and landline numbers carry 10 to 13 digits (09171234567, +63 917 123 4567, (043) 288 1234).
        // Shorter runs such as dates, amounts, and house numbers are kept.
        $text = preg_replace_callback(self::PHONE_CANDIDATE_PATTERN, function (array $match) {
            $digits = strlen(preg_replace('/\D/', '', $match[0]) ?? '');

            return $digits >= 10 && $digits <= 13 ? self::PHONE_PLACEHOLDER : $match[0];
        }, $text) ?? '';

        $text = preg_replace(self::LOCAL_NUMBER_PATTERN, self::PHONE_PLACEHOLDER, $text) ?? '';

        return mb_substr(trim($text), 0, max(1, (int) config('barangayassist.ai.max_input_chars')));
    }
}
