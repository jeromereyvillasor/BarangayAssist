<?php

namespace App\Services\Ai;

use App\Services\Ai\Contracts\ConcernClassifier;

/**
 * Used whenever no AI provider is configured (the default until a provider is
 * chosen and LGU/DPO approval is given). Every analysis is recorded as
 * "failed" with the code "not_configured", and personnel classify the
 * concern manually.
 */
class UnconfiguredClassifier implements ConcernClassifier
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function provider(): ?string
    {
        return null;
    }

    public function model(): ?string
    {
        return null;
    }

    public function classify(ClassificationInput $input): ClassificationResult
    {
        return ClassificationResult::failed('not_configured');
    }
}
