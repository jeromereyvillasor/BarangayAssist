<?php

namespace App\Policies;

use App\Models\EventRequest;
use App\Models\Role;
use App\Models\User;

/**
 * Staff access to barangay event requests (Phase 7, E6). Administrators and
 * Authorized Personnel review requests municipality-wide; Assigned Personnel
 * and the resident role have no access. Requesters use reference-number
 * tracking instead. Workflow rules (which decision is allowed in which status)
 * live in EventRequestDecisionService.
 */
class EventRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->isReviewer($user);
    }

    public function view(User $user, EventRequest $eventRequest): bool
    {
        return $this->isReviewer($user);
    }

    public function decide(User $user, EventRequest $eventRequest): bool
    {
        return $this->isReviewer($user);
    }

    public function addNote(User $user, EventRequest $eventRequest): bool
    {
        return $this->isReviewer($user);
    }

    public function downloadAttachment(User $user, EventRequest $eventRequest): bool
    {
        return $this->isReviewer($user);
    }

    private function isReviewer(User $user): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL);
    }
}
