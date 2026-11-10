<?php

namespace Database\Factories\Concerns;

use App\Models\Role;
use App\Models\User;
use LogicException;

/**
 * Reviewers for factory-made decisions. Only Administrators and Authorized
 * Personnel with an active account may classify concerns (ConcernPolicy::review)
 * or decide event requests (EventRequestPolicy::decide), so a factory record
 * never shows a decision the real workflow would refuse.
 */
trait CreatesWorkflowReviewers
{
    /** The roles that may review, as enforced by the policies. */
    private const REVIEWER_ROLES = [Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL];

    /** A new Authorized Personnel account, the usual reviewer. */
    private static function defaultReviewer(): User
    {
        return User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
    }

    /** Refuses a supplied reviewer the real workflow would not accept; never changes their role. */
    private static function assertReviewer(User $reviewer): void
    {
        if (! $reviewer->hasRole(...self::REVIEWER_ROLES)) {
            throw new LogicException("User {$reviewer->user_id} cannot be a reviewer: only Administrators and Authorized Personnel review concerns and decide event requests.");
        }

        if (! $reviewer->isActive()) {
            throw new LogicException("User {$reviewer->user_id} cannot be a reviewer: the account is not active.");
        }
    }
}
