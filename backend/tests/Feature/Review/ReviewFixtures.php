<?php

namespace Tests\Feature\Review;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\Ai\Contracts\ConcernClassifier;
use App\Services\Ai\FakeClassifier;

/**
 * Phase 6 test records. Offices, personnel, and routing rules are invented
 * test data in the in-memory database only; none of them describe real LGU
 * offices or staff.
 */
trait ReviewFixtures
{
    protected function barangayId(string $name): int
    {
        return Barangay::where('barangay_name', $name)->value('barangay_id');
    }

    protected function categoryId(string $name): int
    {
        return ConcernCategory::where('category_name', $name)->value('category_id');
    }

    protected function office(string $name = 'Test Municipal Office', array $attributes = []): Office
    {
        return Office::create(['office_name' => $name, ...$attributes]);
    }

    protected function personnelIn(Office $office, string $role = Role::ASSIGNED_PERSONNEL, array $account = [], array $attributes = []): Personnel
    {
        $user = User::factory()->role($role)->create($account);

        return Personnel::create(['user_id' => $user->user_id, 'office_id' => $office->office_id, 'position' => 'Test position', ...$attributes]);
    }

    protected function rule(int $categoryId, Office $office, ?int $barangayId = null, ?Personnel $personnel = null, array $attributes = []): RoutingDestination
    {
        return RoutingDestination::create([
            'category_id' => $categoryId,
            'office_id' => $office->office_id,
            'barangay_id' => $barangayId,
            'personnel_id' => $personnel?->personnel_id,
            ...$attributes,
        ]);
    }

    /** Switches the classifier to the test-only fake and returns it. */
    protected function useFakeClassifier(): FakeClassifier
    {
        config(['barangayassist.ai.provider' => FakeClassifier::PROVIDER]);
        $this->app->forgetInstance(ConcernClassifier::class);

        return app(ConcernClassifier::class);
    }
}
