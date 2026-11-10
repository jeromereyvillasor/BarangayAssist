<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\EventRequestDecisionRequest;
use App\Http\Requests\Staff\ListEventRequestsRequest;
use App\Http\Requests\Staff\StoreEventRequestNoteRequest;
use App\Http\Resources\StaffEventRequestDetailResource;
use App\Http\Resources\StaffEventRequestListResource;
use App\Models\EventRequest;
use App\Services\EventRequests\EventRequestDecisionService;
use App\Services\EventRequests\EventRequestNoteService;
use App\Services\ReferenceNumberService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Event request review for Administrators and Authorized Personnel (Phase 7,
 * E6). Decisions are always made by a signed-in reviewer; nothing here is
 * automated.
 */
class EventRequestController extends Controller
{
    public function index(ListEventRequestsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $search = trim((string) ($filters['search'] ?? ''));

        $eventRequests = EventRequest::query()
            ->with(['barangay:barangay_id,barangay_name', 'latestPublicHistory'])
            ->withCount('attachments')
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['awaiting_decision'] ?? false, fn ($q) => $q->whereIn('status', EventRequest::OPEN_STATUSES))
            ->when($filters['barangay_id'] ?? null, fn ($q, $id) => $q->where('barangay_id', $id))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('reference_no', 'like', '%'.addcslashes(ReferenceNumberService::normalize($search), '%_\\').'%')
                ->orWhereRaw('LOWER(event_title) LIKE ?', ['%'.addcslashes(mb_strtolower($search), '%_\\').'%'])))
            // Inclusive proposed-date range as plain comparisons on the column, so the
            // idx_event_requests_date index can be used (whereDate() wraps it in DATE()).
            // "Before the next day" keeps the end date inclusive however the date is stored.
            ->when($filters['date_from'] ?? null, fn ($q, $from) => $q->where('proposed_date', '>=', $from))
            ->when($filters['date_to'] ?? null, fn ($q, $to) => $q->where('proposed_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString()))
            // ?sort= (allow-listed) or the default: newest submission first.
            ->tap(fn ($q) => $request->applySort($q, 'event_request_id', fn ($d) => $d->orderByDesc('submitted_at')->orderByDesc('event_request_id')))
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        return $this->ok(StaffEventRequestListResource::collection($eventRequests));
    }

    public function show(EventRequest $eventRequest): JsonResponse
    {
        Gate::authorize('view', $eventRequest);

        return $this->ok(new StaffEventRequestDetailResource($eventRequest->load(StaffEventRequestDetailResource::RELATIONS)));
    }

    public function decide(EventRequestDecisionRequest $request, EventRequest $eventRequest, EventRequestDecisionService $decisions): JsonResponse
    {
        $updated = $decisions->decide(
            $eventRequest,
            $request->user(),
            $request->validated('action'),
            $request->validated('remarks'),
            (int) $request->validated('expected_history_id'),
        );

        return $this->ok(new StaffEventRequestDetailResource($updated->fresh()->load(StaffEventRequestDetailResource::RELATIONS)));
    }

    public function addNote(StoreEventRequestNoteRequest $request, EventRequest $eventRequest, EventRequestNoteService $notes): JsonResponse
    {
        $updated = $notes->add($eventRequest, $request->user(), $request->validated('note'));

        return $this->ok(new StaffEventRequestDetailResource($updated->fresh()->load(StaffEventRequestDetailResource::RELATIONS)), 201);
    }
}
