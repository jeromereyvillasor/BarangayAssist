<?php

namespace App\Services;

use App\Models\RoutingDestination;
use Illuminate\Support\Collection;

/**
 * The result of automatic municipal routing for one concern category
 * (RoutingConfigurationService::municipalDestination()).
 *
 * Exactly one of these holds:
 * - routed:    one usable municipality-wide rule; $rule is it;
 * - a problem: ROUTING_MISSING (no usable rule) or ROUTING_AMBIGUOUS (more than
 *              one). Then $rule is null; $candidates lists the ambiguous rules.
 *
 * The resolver never picks one of several rules.
 */
final readonly class RoutingDecision
{
    public const MISSING = 'ROUTING_MISSING';

    public const AMBIGUOUS = 'ROUTING_AMBIGUOUS';

    /** @param  Collection<int, RoutingDestination>  $candidates */
    private function __construct(
        public ?RoutingDestination $rule,
        public ?string $problem,
        public Collection $candidates,
    ) {}

    /** @param  Collection<int, RoutingDestination>  $usableRules */
    public static function from(Collection $usableRules): self
    {
        return match ($usableRules->count()) {
            0 => new self(null, self::MISSING, $usableRules),
            1 => new self($usableRules->first(), null, $usableRules),
            default => new self(null, self::AMBIGUOUS, $usableRules),
        };
    }

    public function routed(): bool
    {
        return $this->rule !== null;
    }

    public function officeId(): ?int
    {
        return $this->rule?->office_id;
    }

    /** A short staff-facing explanation of the problem, or null when routed. Never shown to residents. */
    public function problemMessage(string $categoryName): ?string
    {
        return match ($this->problem) {
            self::MISSING => "No active municipality-wide routing rule sends {$categoryName} concerns to an active municipal office. An administrator must configure one before this concern can be assigned.",
            self::AMBIGUOUS => "{$categoryName} has more than one active municipality-wide routing rule ("
                .$this->candidates->map(fn (RoutingDestination $rule) => $rule->office?->office_name)->implode(', ')
                .'). The system does not choose between them. An administrator must keep only one before this concern can be assigned.',
            default => null,
        };
    }
}
