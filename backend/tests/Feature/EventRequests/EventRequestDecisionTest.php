<?php

namespace Tests\Feature\EventRequests;

use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use App\Models\Role;
use App\Models\User;
use App\Services\EventRequests\EventRequestDecisionService;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Reviewer decisions and the status transition table (research FR 126–127;
 * E7, E8, E10, E12), plus internal notes (E1).
 */
class EventRequestDecisionTest extends AdminTestCase
{
    use EventRequestTestHelpers;

    private EventRequest $eventRequest;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->eventRequest = $this->submitted();
        $this->reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL, ['full_name' => 'Test Event Reviewer']);
    }

    private function latestId(): int
    {
        return (int) EventRequestHistory::where('event_request_id', $this->eventRequest->event_request_id)->max('history_id');
    }

    private function decide(string $action, ?string $remarks = null, ?int $expected = null): TestResponse
    {
        return $this->postJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}/decision", [
            'action' => $action,
            'remarks' => $remarks,
            'expected_history_id' => $expected ?? $this->latestId(),
        ]);
    }

    private function setStatus(string $status): void
    {
        $this->eventRequest->update(['status' => $status]);
    }

    /** @return array<string, array{string, string, string, ?string}> */
    public static function allowedTransitions(): array
    {
        $remark = 'Please attach the endorsement letter from the Purok leader.';

        return [
            'start review from submitted' => ['submitted', 'start_review', 'for_review', null],
            'request information from submitted' => ['submitted', 'request_information', 'for_revision', $remark],
            'request revision from submitted' => ['submitted', 'request_revision', 'for_revision', $remark],
            'request information from for review' => ['for_review', 'request_information', 'for_revision', $remark],
            'request revision from for review' => ['for_review', 'request_revision', 'for_revision', $remark],
            'approve from submitted' => ['submitted', 'approve', 'approved', null],
            'approve from for review' => ['for_review', 'approve', 'approved', 'Approved with the condition that the court is cleaned afterwards.'],
            'reject from submitted' => ['submitted', 'reject', 'rejected', 'The venue is reserved for a municipal activity.'],
            'reject from for review' => ['for_review', 'reject', 'rejected', 'The venue is reserved for a municipal activity.'],
            'reject from for revision' => ['for_revision', 'reject', 'rejected', 'No response was received to the revision request.'],
        ];
    }

    #[DataProvider('allowedTransitions')]
    public function test_allowed_transitions_record_the_reviewer_and_are_public(string $from, string $action, string $to, ?string $remarks): void
    {
        $this->setStatus($from);

        $this->decide($action, $remarks)->assertOk()->assertJsonPath('data.status', $to);

        $entry = EventRequestHistory::orderByDesc('history_id')->first();
        $this->assertSame(
            [EventRequestDecisionService::TRANSITIONS[$action]['decision'], $from, $to, $remarks, $this->reviewer->user_id, true],
            [$entry->decision, $entry->previous_status, $entry->new_status, $entry->remarks, $entry->reviewed_by, $entry->is_public],
        );
        $this->assertSame($to, $this->eventRequest->fresh()->status);
    }

    /** @return array<string, array{string, string}> */
    public static function refusedTransitions(): array
    {
        return [
            'start review twice' => ['for_review', 'start_review'],
            'start review while for revision' => ['for_revision', 'start_review'],
            'approve while for revision' => ['for_revision', 'approve'],
            'request revision while for revision' => ['for_revision', 'request_revision'],
            'approve an approved request' => ['approved', 'approve'],
            'reject an approved request' => ['approved', 'reject'],
            'reopen an approved request' => ['approved', 'start_review'],
            'approve a rejected request' => ['rejected', 'approve'],
            'request revision of a rejected request' => ['rejected', 'request_revision'],
        ];
    }

    #[DataProvider('refusedTransitions')]
    public function test_refused_transitions_change_nothing(string $from, string $action): void
    {
        $this->setStatus($from);
        $before = EventRequestHistory::count();

        $this->decide($action, 'A sufficiently long remark for the decision.')
            ->assertStatus(409)
            ->assertJsonPath('success', false);

        $this->assertSame($from, $this->eventRequest->fresh()->status);
        $this->assertSame($before, EventRequestHistory::count());
    }

    public function test_remarks_are_required_for_revision_requests_and_rejections(): void
    {
        foreach (['request_information', 'request_revision'] as $action) {
            $this->decide($action)->assertUnprocessable()->assertJsonValidationErrors(['remarks' => 'Explain what the submitter needs to provide or change.']);
        }
        $this->decide('reject', '   ')->assertUnprocessable()->assertJsonValidationErrors(['remarks' => 'Give the reason for rejecting the suggestion.']);
        $this->decide('reject', 'Too short')->assertUnprocessable()->assertJsonValidationErrors('remarks');
        $this->decide('approve', str_repeat('a', 1001))->assertUnprocessable()->assertJsonValidationErrors('remarks');
        $this->decide('publish')->assertUnprocessable()->assertJsonValidationErrors('action');

        $this->assertSame('submitted', $this->eventRequest->fresh()->status);
        $this->decide('start_review')->assertOk();
    }

    public function test_a_decision_on_a_changed_request_is_refused(): void
    {
        $seen = $this->latestId();
        $this->decide('start_review')->assertOk();

        $this->decide('approve', null, $seen)
            ->assertStatus(409)
            ->assertJsonPath('message', EventRequestDecisionService::STALE_MESSAGE);
        $this->postJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}/decision", ['action' => 'approve'])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_history_id');

        $this->assertSame('for_review', $this->eventRequest->fresh()->status);
    }

    public function test_full_workflow_with_requester_update_and_public_view(): void
    {
        $this->decide('start_review')->assertOk()->assertJsonPath('data.allowed_actions', ['request_information', 'request_revision', 'approve', 'reject']);
        $this->decide('request_revision', 'Please attach the endorsement letter from the Purok leader.')->assertOk()
            ->assertJsonPath('data.allowed_actions', ['reject']);

        $this->track($this->eventRequest->reference_no)
            ->assertJsonPath('data.can_resubmit', true)
            ->assertJsonPath('data.revision_request.remarks', 'Please attach the endorsement letter from the Purok leader.');

        $this->resubmit($this->eventRequest, ['response_note' => 'The endorsement letter is attached.'], [$this->pdf()])->assertOk();
        $detail = $this->getJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.history.3.decision', 'resubmitted')
            ->assertJsonPath('data.history.3.recorded_by', 'Requester')
            ->assertJsonPath('data.history.1.recorded_by', 'Test Event Reviewer');

        $this->decide('approve', 'Approved. Coordinate with the barangay hall for the venue key.', $detail->json('data.latest_history_id'))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.allowed_actions', []);

        $public = $this->track($this->eventRequest->reference_no)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonCount(5, 'data.timeline')
            ->assertJsonPath('data.timeline.4.remarks', 'Approved. Coordinate with the barangay hall for the venue key.')
            ->getContent();
        $this->assertStringNotContainsString('Test Event Reviewer', $public);
    }

    public function test_internal_notes_are_private_and_never_change_the_status(): void
    {
        $url = "/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}/notes";

        $this->postJson($url, ['note' => 'Checked the venue calendar; the court is free that day.'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.history.1.decision', 'internal_note')
            ->assertJsonPath('data.history.1.is_public', false)
            ->assertJsonPath('data.history.1.recorded_by', 'Test Event Reviewer');

        $note = EventRequestHistory::where('decision', 'internal_note')->sole();
        $this->assertSame(['submitted', 'submitted', false, $this->reviewer->user_id], [$note->previous_status, $note->new_status, $note->is_public, $note->reviewed_by]);

        // Notes are allowed on final requests too.
        $this->decide('reject', 'The venue is reserved for a municipal activity.')->assertOk();
        $this->postJson($url, ['note' => 'Requester called; advised to choose another date.'])->assertCreated()->assertJsonPath('data.status', 'rejected');

        $this->postJson($url, ['note' => ''])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($url, ['note' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors('note');

        $public = $this->track($this->eventRequest->reference_no)->assertOk()->assertJsonCount(2, 'data.timeline')->getContent();
        $this->assertStringNotContainsString('venue calendar', $public);
        $this->assertStringNotContainsString('Requester called', $public);
        $this->assertStringNotContainsString('internal_note', $public);
    }

    public function test_a_note_makes_an_open_decision_form_stale(): void
    {
        $seen = $this->latestId();
        $this->postJson("/api/v1/staff/event-requests/{$this->eventRequest->event_request_id}/notes", ['note' => 'Another reviewer is checking this.'])->assertCreated();

        $this->decide('approve', null, $seen)->assertStatus(409);
    }

    public function test_administrators_may_decide_too(): void
    {
        $admin = $this->actingAsAdmin();

        $this->decide('approve')->assertOk();
        $this->assertSame($admin->user_id, EventRequestHistory::orderByDesc('history_id')->value('reviewed_by'));
    }
}
