<?php

namespace App\Services\Ai;

use JsonException;

/**
 * Checks a provider answer before anything from it is stored. Every
 * classifier, including future provider adapters, must use it.
 *
 * Expected shape: {"category_id": int|null, "confidence": number|null, "reason": string|null}
 * - category_id must be one of the IDs sent in the input (no invented IDs);
 *   null means no listed category fits.
 * - confidence, when given, must be between 0 and 1.
 * - reason is shortened to REASON_MAX_LENGTH characters.
 *
 * Any other answer becomes an "invalid" result with a short error code, and
 * no part of it is kept.
 */
class ClassifierResponseValidator
{
    public const REASON_MAX_LENGTH = 300;

    /**
     * @param  mixed  $payload  decoded JSON (array) or the raw JSON text
     * @param  list<int>  $allowedCategoryIds
     */
    public function validate(mixed $payload, array $allowedCategoryIds): ClassificationResult
    {
        if (is_string($payload)) {
            try {
                $payload = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return ClassificationResult::invalid('invalid_json');
            }
        }

        if (! is_array($payload) || array_is_list($payload) || ! array_key_exists('category_id', $payload)) {
            return ClassificationResult::invalid('schema_invalid');
        }

        $categoryId = $payload['category_id'];
        $confidence = $payload['confidence'] ?? null;
        $reason = $payload['reason'] ?? null;

        if ($categoryId !== null && ! is_int($categoryId)) {
            return ClassificationResult::invalid('schema_invalid');
        }
        if ($confidence !== null && (! (is_int($confidence) || is_float($confidence)) || $confidence < 0 || $confidence > 1)) {
            return ClassificationResult::invalid('schema_invalid');
        }
        if ($reason !== null && ! is_string($reason)) {
            return ClassificationResult::invalid('schema_invalid');
        }

        if ($categoryId !== null && ! in_array($categoryId, $allowedCategoryIds, true)) {
            return ClassificationResult::invalid('category_not_allowed');
        }

        $reason = $reason === null ? null : trim(preg_replace('/\s+/u', ' ', $reason) ?? '');

        return ClassificationResult::completed(
            $categoryId,
            $confidence === null ? null : round((float) $confidence, 3),
            $reason === null || $reason === '' ? null : mb_strimwidth($reason, 0, self::REASON_MAX_LENGTH, '…'),
        );
    }
}
