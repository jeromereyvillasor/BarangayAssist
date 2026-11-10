<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ends every stored session of a user, so a password reset or deactivation
 * also signs that user out everywhere (for example a session on a stolen
 * device). It removes the user's rows from the sessions table; the next
 * request with an old session cookie finds no session and is signed out.
 *
 * Only the "database" session driver stores sessions per user. With any other
 * driver this is a no-op, and deactivated accounts are still refused on their
 * next request by the "active" middleware.
 */
class SessionTerminationService
{
    /** @return int the number of sessions ended */
    public function endAllFor(User $user): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->user_id)
            ->delete();
    }
}
