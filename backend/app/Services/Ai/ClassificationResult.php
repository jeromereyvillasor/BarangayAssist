<?php

namespace App\Services\Ai;

/**
 * A checked classifier outcome, matching ai_classifications.result_status:
 * - completed: a valid answer (the category may be null when none fits)
 * - failed: no answer (not configured, or the service was unavailable)
 * - invalid: an answer that failed validation; nothing from it is kept
 *
 * errorCode is a short internal code (see AiClassification::ERROR_GROUPS),
 * never provider text.
 */
final readonly class ClassificationResult
{
    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const INVALID = 'invalid';

    private function __construct(
        public string $status,
        public ?int $categoryId = null,
        public ?float $confidence = null,
        public ?string $reason = null,
        public ?string $errorCode = null,
    ) {}

    public static function completed(?int $categoryId, ?float $confidence, ?string $reason): self
    {
        return new self(self::COMPLETED, $categoryId, $confidence, $reason);
    }

    public static function failed(string $errorCode): self
    {
        return new self(self::FAILED, errorCode: $errorCode);
    }

    public static function invalid(string $errorCode): self
    {
        return new self(self::INVALID, errorCode: $errorCode);
    }
}
