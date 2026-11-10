<?php

namespace App\Jobs;

use App\Services\Concerns\ConcernClassificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the AI-assisted analysis of one concern outside the resident's
 * request (D2). Needs a queue worker (php artisan queue:work).
 *
 * Temporary service errors are retried up to AI_MAX_ATTEMPTS attempts in
 * total; the final outcome is recorded once. Unexpected errors are recorded
 * as "unexpected_error" when the job finally fails. Manual review never
 * depends on this job.
 */
class ClassifyConcern implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    /** @var list<int> seconds before the second and later attempts */
    public array $backoff = [15, 60];

    public function __construct(public readonly int $concernId)
    {
        $this->tries = max(1, (int) config('barangayassist.ai.max_attempts'));
        $this->timeout = (int) config('barangayassist.ai.timeout_seconds') + 15;
    }

    public function handle(ConcernClassificationService $classification): void
    {
        $classification->analyse($this->concernId, $this->isFinalAttempt());
    }

    public function failed(?Throwable $exception): void
    {
        // The exception message may contain provider output, so only its class is logged.
        Log::warning('Concern AI analysis job failed.', [
            'concern_id' => $this->concernId,
            'exception' => $exception === null ? null : $exception::class,
        ]);

        app(ConcernClassificationService::class)->recordFailure($this->concernId, 'unexpected_error');
    }

    /** The sync driver cannot retry later, so every attempt there is final. */
    private function isFinalAttempt(): bool
    {
        return $this->job === null
            || $this->job->getConnectionName() === 'sync'
            || $this->attempts() >= $this->tries;
    }
}
