<?php

namespace Tests\Support;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Test-only controller used by ApiResponseContractTest. It is registered on
 * temporary routes inside the test, never in routes/api.php, and exposes the
 * protected ok() helper with the same response shapes the real controllers use.
 */
class ApiContractFixtureController extends Controller
{
    public function plain(): JsonResponse
    {
        return $this->ok(['reference_no' => 'BA-C-2026-TEST0001']);
    }

    public function resource(): JsonResponse
    {
        return $this->ok(JsonResource::make(['id' => 7, 'name' => 'Anilao']));
    }

    public function collection(): JsonResponse
    {
        return $this->ok(JsonResource::collection([['id' => 1], ['id' => 2]]));
    }

    public function paginated(): JsonResponse
    {
        $page = new LengthAwarePaginator([['id' => 1], ['id' => 2]], 3, 2, 1, ['path' => url('/api/v1/__contract/paginated')]);

        return $this->ok(JsonResource::collection($page));
    }

    public function created(): JsonResponse
    {
        return $this->ok(JsonResource::make(['id' => 9]), 201);
    }

    public function accepted(): JsonResponse
    {
        return $this->ok(['queued' => true], 202);
    }

    /** Lets the test call ok() with any status code. */
    public function respond(mixed $data, int $status): JsonResponse
    {
        return $this->ok($data, $status);
    }
}
