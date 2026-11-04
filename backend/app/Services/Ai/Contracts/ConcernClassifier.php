<?php

namespace App\Services\Ai\Contracts;

use App\Services\Ai\ClassificationInput;
use App\Services\Ai\ClassificationResult;
use App\Services\Ai\TransientClassifierException;

/**
 * Suggests a concern category from a sanitized description (research FR:
 * "analyze the concern description using the AI-assisted classification
 * component"). The suggestion is advisory: it never chooses an office or
 * personnel, and authorized personnel confirm or change it.
 *
 * Implementations must check provider output with ClassifierResponseValidator,
 * so only an active category from the input can be suggested.
 */
interface ConcernClassifier
{
    /** Whether a provider is configured and may be called. */
    public function isAvailable(): bool;

    /** Short provider name stored with each result, e.g. "fake". */
    public function provider(): ?string;

    public function model(): ?string;

    /**
     * @throws TransientClassifierException when the service is unreachable or busy and a retry may succeed
     */
    public function classify(ClassificationInput $input): ClassificationResult;
}
