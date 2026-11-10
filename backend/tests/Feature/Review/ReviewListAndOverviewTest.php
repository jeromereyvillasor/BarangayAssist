<?php

namespace Tests\Feature\Review;

use App\Models\Concern;
use App\Models\Role;
use App\Services\Concerns\ConcernClassificationService;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;

/**
 * Phase 6 additions to the staff concern list and the dashboard overview.
 */
class ReviewListAndOverviewTest extends AdminTestCase
{
    use ConcernTestHelpers, ReviewFixtures;

    public function test_list_shows_ai_suggestion_beside_the_confirmed_result_and_filters_awaiting_review(): void
    {
        foreach (range(1, 4) as $i) {
            $this->submitConcern(['location' => "Test location {$i}"])->assertCreated();
        }
        [$notAnalysed, $suggested, $noSuggestion, $assigned] = Concern::orderBy('concern_id')->get()->all();
        $infrastructure = $this->categoryId('Infrastructure');
        $fake = $this->useFakeClassifier();
        $classification = app(ConcernClassificationService::class);
        $fake->respondWith(['category_id' => $infrastructure], ['category_id' => null], ['category_id' => $infrastructure]);
        $classification->analyse($suggested->concern_id);
        $classification->analyse($noSuggestion->concern_id);
        $ai = $classification->analyse($assigned->concern_id);

        $office = $this->office();
        $this->rule($infrastructure, $office);
        $personnel = $this->personnelIn($office);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->postJson("/api/v1/staff/concerns/{$assigned->concern_id}/review", [
            'ai_id' => $ai->ai_id, 'category_id' => $infrastructure, 'office_id' => $office->office_id, 'personnel_id' => $personnel->personnel_id,
            'remarks' => 'Office configured after the analysis.',
        ])->assertOk();

        $rows = collect($this->getJson('/api/v1/staff/concerns?per_page=50')->assertOk()->json('data'))->keyBy('concern_id');
        $this->assertSame(['none', null, false], [$rows[$notAnalysed->concern_id]['ai_status'], $rows[$notAnalysed->concern_id]['ai_category'], $rows[$notAnalysed->concern_id]['confirmed']]);
        $this->assertSame(['suggested', 'Infrastructure', false], [$rows[$suggested->concern_id]['ai_status'], $rows[$suggested->concern_id]['ai_category'], $rows[$suggested->concern_id]['confirmed']]);
        $this->assertSame(['no_suggestion', null], [$rows[$noSuggestion->concern_id]['ai_status'], $rows[$noSuggestion->concern_id]['ai_category']]);
        $this->assertSame(['suggested', 'Infrastructure', true, 'Test Municipal Office'], [$rows[$assigned->concern_id]['ai_status'], $rows[$assigned->concern_id]['ai_category'], $rows[$assigned->concern_id]['confirmed'], $rows[$assigned->concern_id]['office']]);

        $awaiting = collect($this->getJson('/api/v1/staff/concerns?awaiting_review=1')->assertOk()->json('data'))->pluck('concern_id')->sort()->values()->all();
        $this->assertSame([$notAnalysed->concern_id, $suggested->concern_id, $noSuggestion->concern_id], $awaiting);
        $this->getJson('/api/v1/staff/concerns?awaiting_review=maybe')->assertUnprocessable()->assertJsonValidationErrors('awaiting_review');
    }

    public function test_overview_reports_ai_readiness_to_administrators_only(): void
    {
        $this->actingAsAdmin();
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.ai_service_configured', false);

        $this->useFakeClassifier();
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.ai_service_configured', true);

        foreach ([Role::AUTHORIZED_PERSONNEL, Role::ASSIGNED_PERSONNEL] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.ai_service_configured', null);
        }
    }
}
