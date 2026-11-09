<?php

namespace App\Services;

/**
 * Random, non-sequential reference numbers such as BA-C-2026-7K4MQ9XD.
 *
 * The 8-character code uses 32 symbols without look-alikes (no 0, 1, I, O),
 * about 40 bits of randomness, so references cannot be guessed by counting.
 * Uniqueness is guaranteed by the UNIQUE index on reference_no; callers
 * regenerate on a collision.
 */
class ReferenceNumberService
{
    public const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public const CODE_LENGTH = 8;

    public const CONCERN_PREFIX = 'BA-C';

    /** Matches a concern reference number after normalize(). */
    public const CONCERN_PATTERN = '/^BA-C-\d{4}-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$/';

    public const EVENT_REQUEST_PREFIX = 'BA-E';

    /** Matches an event request reference number after normalize(). */
    public const EVENT_REQUEST_PATTERN = '/^BA-E-\d{4}-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$/';

    public function concern(): string
    {
        return self::CONCERN_PREFIX.'-'.now()->format('Y').'-'.$this->code();
    }

    public function eventRequest(): string
    {
        return self::EVENT_REQUEST_PREFIX.'-'.now()->format('Y').'-'.$this->code();
    }

    /** Upper-cases and removes spaces, so "ba-c-2026-7k4m q9xd" still matches. */
    public static function normalize(?string $value): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $value) ?? '');
    }

    private function code(): string
    {
        $code = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }
}
