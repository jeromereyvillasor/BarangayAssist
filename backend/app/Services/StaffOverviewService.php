<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\EventRequest;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\Ai\Contracts\ConcernClassifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Real counts for the staff dashboard, scoped to what each role is allowed to see:
 * - administrator: concerns, event requests, and configuration readiness
 * - authorized personnel: concerns and event requests
 * - assigned personnel: only concerns currently assigned to them
 */
class StaffOverviewService
{
    public function __construct(private readonly ConcernClassifier $classifier) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $isAssignedOnly = $user->hasRole(Role::ASSIGNED_PERSONNEL);

        return [
            'scope' => $isAssignedOnly ? 'assigned' : 'all',
            'concerns' => $isAssignedOnly ? $this->assignedConcerns($user) : $this->countByStatus(Concern::query(), Concern::STATUSES),
            'event_requests' => $isAssignedOnly ? null : $this->countByStatus(EventRequest::query(), EventRequest::STATUSES),
            'configuration' => $user->hasRole(Role::ADMINISTRATOR) ? $this->configuration() : null,
            // Whether an AI provider is configured; never any setting value.
            'ai_service_configured' => $user->hasRole(Role::ADMINISTRATOR) ? $this->classifier->isAvailable() : null,
        ];
    }

    /** @return array{total: int, by_status: array<string, int>} */
    private function assignedConcerns(User $user): array
    {
        $personnelIds = Personnel::where('user_id', $user->user_id)->pluck('personnel_id');

        $query = Concern::whereIn('concern_id', Assignment::where('is_current', true)
            ->whereIn('assigned_personnel_id', $personnelIds)
            ->select('concern_id'));

        return $this->countByStatus($query, Concern::STATUSES);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  string[]  $statuses
     * @return array{total: int, by_status: array<string, int>}
     */
    private function countByStatus($query, array $statuses): array
    {
        $counts = $query->toBase()->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status');

        $byStatus = [];
        foreach ($statuses as $status) {
            $byStatus[$status] = (int) ($counts[$status] ?? 0);
        }

        return ['total' => array_sum($byStatus), 'by_status' => $byStatus];
    }

    /** @return array<string, int> */
    private function configuration(): array
    {
        return [
            'barangays' => Barangay::where('status', 'active')->count(),
            'categories' => ConcernCategory::where('status', 'active')->count(),
            'offices' => Office::where('status', 'active')->count(),
            'personnel' => Personnel::where('status', 'active')->count(),
            'routing_destinations' => RoutingDestination::where('status', 'active')->count(),
            'staff_accounts' => User::where('account_status', 'active')->count(),
        ];
    }
}
