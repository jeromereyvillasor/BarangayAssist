<?php

namespace Tests\Feature\Review;

use App\Jobs\ClassifyConcern;
use App\Models\AiClassification;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Role;
use App\Services\Ai\FakeClassifier;
use App\Services\Ai\TransientClassifierException;
use App\Services\Concerns\ConcernClassificationService;
use App\Services\Concerns\PublicHistoryWording;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;

/**
 * The queued AI-assisted analysis (D2, D4, D8), processed by a real database
 * queue worker on the in-memory SQLite database.
 */
class ConcernClassificationTest extends AdminTestCase
{
    use ConcernTestHelpers, ReviewFixtures;

    private function submitAndGetConcern(array $overrides = []): Concern
    {
        $this->submitConcern($overrides)->assertCreated();

        return Concern::latest('concern_id')->first();
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    }

    public function test_submission_queues_one_analysis_and_does_not_wait_for_it(): void
    {
        $concern = $this->submitAndGetConcern();

        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringContainsString('ClassifyConcern', DB::table('jobs')->value('payload'));
        $this->assertSame('submitted', $concern->status);
        $this->assertSame(0, AiClassification::count());
    }

    public function test_submission_succeeds_when_the_analysis_cannot_be_queued(): void
    {
        config(['queue.default' => 'missing-connection']);
        Log::spy();

        $concern = $this->submitAndGetConcern();

        $this->assertSame('submitted', $concern->status);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'Concern AI analysis could not be queued.'
            && $context['concern_id'] === $concern->concern_id)->once();
    }

    public function test_unconfigured_service_records_a_failure_and_moves_the_concern_to_review(): void
    {
        $concern = $this->submitAndGetConcern();

        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('failed', $ai->result_status);
        $this->assertSame('not_configured', $ai->error_message);
        $this->assertNull($ai->provider);
        $this->assertNull($ai->suggested_category_id);
        $this->assertSame('not_configured', $ai->unavailableReason());

        $this->assertSame('for_review', $concern->fresh()->status);
        $entry = ConcernStatusHistory::where('concern_id', $concern->concern_id)->latest('history_id')->first();
        $this->assertSame(['submitted', 'for_review', PublicHistoryWording::UNDER_REVIEW, true, null], [
            $entry->previous_status, $entry->new_status, $entry->remarks, (bool) $entry->is_public, $entry->updated_by,
        ]);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_completed_suggestion_uses_the_municipal_route_and_ignores_legacy_barangay_rules(): void
    {
        $fake = $this->useFakeClassifier();
        $infrastructure = $this->categoryId('Infrastructure');
        $municipal = $this->office('Test Municipal Office');
        $barangayOffice = $this->office('Test Poblacion Office', ['barangay_id' => $this->barangayId('Poblacion')]);
        $default = $this->personnelIn($municipal, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Test Default Personnel']);
        $this->rule($infrastructure, $municipal, null, $default);
        // A legacy barangay-specific rule for the concern's own barangay is not used.
        $this->rule($infrastructure, $barangayOffice, $this->barangayId('Poblacion'), $this->personnelIn($barangayOffice));
        $fake->respondWith(['category_id' => $infrastructure, 'confidence' => 0.82, 'reason' => 'A broken streetlight is public infrastructure.']);

        $concern = $this->submitAndGetConcern();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('completed', $ai->result_status);
        $this->assertSame([FakeClassifier::PROVIDER, FakeClassifier::MODEL], [$ai->provider, $ai->model]);
        $this->assertSame($infrastructure, $ai->suggested_category_id);
        $this->assertSame($municipal->office_id, $ai->suggested_office_id);
        $this->assertSame($default->personnel_id, $ai->suggested_personnel_id);
        $this->assertSame('Test Municipal Office · Test Default Personnel · Municipality-wide', $ai->suggested_route);
        $this->assertSame('0.820', $ai->confidence);
        $this->assertSame('A broken streetlight is public infrastructure.', $ai->explanation);
        $this->assertNull($ai->error_message);
        $this->assertFalse($ai->isUncertain());
        $this->assertTrue($ai->hasUsableSuggestion());

        // The AI only suggests: the concern's final fields stay empty. In particular the
        // suggested office is NOT an authoritative route: concerns.office_id stays empty
        // until a person confirms the category.
        $concern->refresh();
        $this->assertSame('for_review', $concern->status);
        $this->assertNull($concern->category_id);
        $this->assertNull($concern->office_id);
        $this->assertNull($concern->classified_by);
        $this->assertSame(0, $concern->assignments()->count());
    }

    public function test_no_destination_is_invented_when_no_rule_applies(): void
    {
        $this->useFakeClassifier()->respondWith(['category_id' => $this->categoryId('Sanitation'), 'confidence' => 0.4]);
        // A rule for another category and a legacy barangay-specific rule do not apply.
        $this->rule($this->categoryId('Infrastructure'), $this->office());
        $this->rule($this->categoryId('Sanitation'), $this->office('Test Labasan Office'), $this->barangayId('Labasan'));

        $this->submitAndGetConcern();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('completed', $ai->result_status);
        $this->assertNull($ai->suggested_office_id);
        $this->assertNull($ai->suggested_personnel_id);
        $this->assertNull($ai->suggested_route);
        $this->assertTrue($ai->isUncertain(), 'confidence 0.4 is below the 0.6 threshold');
    }

    public function test_ambiguous_routing_gives_no_suggested_destination(): void
    {
        $sanitation = $this->categoryId('Sanitation');
        $this->rule($sanitation, $this->office('Test First Office'));
        $this->rule($sanitation, $this->office('Test Second Office'));
        $this->useFakeClassifier()->respondWith(['category_id' => $sanitation]);

        $concern = $this->submitAndGetConcern();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame($sanitation, $ai->suggested_category_id);
        $this->assertSame([null, null, null], [$ai->suggested_office_id, $ai->suggested_personnel_id, $ai->suggested_route]);
        $this->assertNull($concern->fresh()->office_id);
    }

    public function test_default_personnel_who_cannot_be_assigned_are_not_suggested(): void
    {
        $infrastructure = $this->categoryId('Infrastructure');
        $office = $this->office();
        $this->rule($infrastructure, $office, null, $this->personnelIn($office, Role::ADMINISTRATOR));
        $this->useFakeClassifier()->respondWith(['category_id' => $infrastructure]);

        $this->submitAndGetConcern();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame($office->office_id, $ai->suggested_office_id);
        $this->assertNull($ai->suggested_personnel_id);
        $this->assertSame('Test Municipal Office · Municipality-wide', $ai->suggested_route);
    }

    public function test_invalid_answer_keeps_nothing_and_still_moves_to_review(): void
    {
        $this->useFakeClassifier()->respondWith(['category_id' => 9999, 'confidence' => 0.99, 'reason' => 'Invented']);

        $concern = $this->submitAndGetConcern();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('invalid', $ai->result_status);
        $this->assertSame('category_not_allowed', $ai->error_message);
        $this->assertNull($ai->suggested_category_id);
        $this->assertNull($ai->explanation);
        $this->assertNull($ai->confidence);
        $this->assertSame('invalid_response', $ai->unavailableReason());
        $this->assertSame('for_review', $concern->fresh()->status);
    }

    public function test_completed_answer_without_a_category_is_uncertain(): void
    {
        $this->useFakeClassifier()->respondWith(['category_id' => null, 'confidence' => 0.9, 'reason' => 'Not covered.']);

        $this->submitAndGetConcern();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('completed', $ai->result_status);
        $this->assertTrue($ai->isUncertain());
        $this->assertFalse($ai->hasUsableSuggestion());
    }

    public function test_only_the_sanitized_description_and_active_categories_are_sent(): void
    {
        $fake = $this->useFakeClassifier();
        ConcernCategory::where('category_name', 'Environment')->update(['status' => 'inactive']);
        Log::spy();

        $concern = $this->submitAndGetConcern([
            'description' => 'The streetlight is broken. Text me at 0917 765 4321 or juan.reyes@example.test for details.',
        ]);
        $this->work();

        $input = $fake->received[0];
        $this->assertSame('The streetlight is broken. Text me at [phone removed] or [email removed] for details.', $input->description);
        foreach (['Maria Santos', self::PHONE_NORMALIZED, 'Maria.Santos@Example.test', $concern->reference_no, 'Purok 3', 'Poblacion', '0917 765 4321', 'juan.reyes'] as $private) {
            $this->assertStringNotContainsStringIgnoringCase($private, json_encode($input), $private);
        }
        $this->assertSame(['Health and Welfare', 'Infrastructure', 'Public Safety', 'Sanitation'], array_column($input->categories, 'category_name'));
        $this->assertSame(['description', 'categories'], array_keys(get_object_vars($input)));

        // Logs carry identifiers only.
        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            $text = $message.json_encode($context);

            return ! str_contains($text, 'streetlight') && ! str_contains($text, 'juan.reyes');
        });
        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($message) => str_contains((string) $message, 'streetlight'))]);
    }

    public function test_temporary_errors_are_retried_and_stored_once(): void
    {
        $infrastructure = $this->categoryId('Infrastructure');
        $this->useFakeClassifier()->respondWith(new TransientClassifierException('timeout'), ['category_id' => $infrastructure]);

        $concern = $this->submitAndGetConcern();
        $this->work();

        $this->assertSame(0, AiClassification::count(), 'nothing stored before the final outcome');
        $this->assertSame('submitted', $concern->fresh()->status);
        $this->assertSame(1, DB::table('jobs')->count(), 'released for a retry');

        $this->travel(20)->seconds();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('completed', $ai->result_status);
        $this->assertSame($infrastructure, $ai->suggested_category_id);
        $this->assertSame('for_review', $concern->fresh()->status);
    }

    public function test_temporary_errors_on_every_attempt_are_recorded_as_one_failure(): void
    {
        $this->useFakeClassifier()->respondWith(new TransientClassifierException('http_5xx'), new TransientClassifierException('timeout'));

        $concern = $this->submitAndGetConcern();
        $this->work();
        $this->travel(20)->seconds();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('failed', $ai->result_status);
        $this->assertSame('timeout', $ai->error_message);
        $this->assertSame('service_unavailable', $ai->unavailableReason());
        $this->assertSame('for_review', $concern->fresh()->status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_unexpected_errors_are_recorded_when_the_job_finally_fails(): void
    {
        $this->useFakeClassifier()->respondWith(new RuntimeException('first'), new RuntimeException('second'));

        $concern = $this->submitAndGetConcern();
        $this->work();
        $this->travel(20)->seconds();
        $this->work();

        $ai = AiClassification::sole();
        $this->assertSame('failed', $ai->result_status);
        $this->assertSame('unexpected_error', $ai->error_message);
        $this->assertSame('for_review', $concern->fresh()->status);
        $this->assertSame(1, DB::table('failed_jobs')->count());
    }

    public function test_analysis_is_skipped_once_personnel_have_classified_the_concern(): void
    {
        $fake = $this->useFakeClassifier();
        $concern = $this->submitAndGetConcern();
        $concern->update(['category_id' => $this->categoryId('Sanitation'), 'classified_at' => now(), 'status' => 'for_review']);

        $this->work();

        $this->assertSame(0, AiClassification::count());
        $this->assertSame([], $fake->received, 'the classifier was not called');
    }

    public function test_no_active_categories_is_recorded_without_calling_the_classifier(): void
    {
        $fake = $this->useFakeClassifier();
        ConcernCategory::query()->update(['status' => 'inactive']);

        $this->submitAndGetConcern();
        $this->work();

        $this->assertSame('no_active_categories', AiClassification::sole()->error_message);
        $this->assertSame([], $fake->received);
    }

    public function test_analyses_per_concern_are_limited_and_reanalysis_adds_no_history(): void
    {
        $this->useFakeClassifier();
        $concern = $this->submitAndGetConcern();
        $service = app(ConcernClassificationService::class);

        $this->assertNotNull($service->analyse($concern->concern_id));
        $this->assertNotNull($service->analyse($concern->concern_id));
        $this->assertNotNull($service->analyse($concern->concern_id));
        $this->assertNull($service->analyse($concern->concern_id));

        $this->assertSame(3, AiClassification::count());
        $this->assertSame(1, ConcernStatusHistory::where('concern_id', $concern->concern_id)->where('new_status', 'for_review')->count());
        $this->assertStringContainsString('limit of 3', $service->analysisBlocker($concern->fresh()));
    }

    public function test_classify_pending_lists_without_changes_unless_asked_to_queue(): void
    {
        Queue::fake();
        $first = $this->submitAndGetConcern();
        $analysed = $this->submitAndGetConcern();
        AiClassification::create(['concern_id' => $analysed->concern_id, 'result_status' => 'failed', 'error_message' => 'not_configured']);

        $this->artisan('barangayassist:classify-pending')
            ->expectsOutputToContain($first->reference_no)
            ->doesntExpectOutputToContain($analysed->reference_no)
            ->doesntExpectOutputToContain('Maria')
            ->expectsOutputToContain('Nothing was changed')
            ->assertSuccessful();
        Queue::assertPushed(ClassifyConcern::class, 2); // the two submissions only

        $this->artisan('barangayassist:classify-pending --queue')->expectsOutputToContain('Queued 1 analysis job')->assertSuccessful();
        Queue::assertPushed(ClassifyConcern::class, 3);
        Queue::assertPushed(ClassifyConcern::class, fn (ClassifyConcern $job) => $job->concernId === $first->concern_id);
    }
}
