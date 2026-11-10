<?php

namespace App\Console\Commands;

use App\Jobs\ClassifyConcern;
use App\Models\Concern;
use Illuminate\Console\Command;

/**
 * Lists "submitted" concerns that have no AI analysis yet (for example,
 * concerns received before Phase 6). It changes nothing unless --queue is
 * given, which queues one analysis job per concern.
 *
 * Running it with --queue against the live database requires the project
 * owner's explicit approval (D12).
 */
class ClassifyPendingConcerns extends Command
{
    protected $signature = 'barangayassist:classify-pending
                            {--queue : Queue an AI analysis for each listed concern}';

    protected $description = 'List (or, with --queue, queue the AI analysis of) submitted concerns without an AI analysis';

    public function handle(): int
    {
        $concerns = Concern::query()
            ->where('status', 'submitted')
            ->whereNull('classified_at')
            ->whereDoesntHave('aiClassifications')
            ->orderBy('submitted_at')
            ->get(['concern_id', 'reference_no', 'submitted_at']);

        if ($concerns->isEmpty()) {
            $this->info('No submitted concerns are waiting for an AI analysis.');

            return self::SUCCESS;
        }

        // Reference numbers and dates only; no resident details.
        $this->table(['Reference number', 'Submitted'], $concerns->map(fn (Concern $c) => [$c->reference_no, $c->submitted_at?->toDateTimeString()])->all());

        if (! $this->option('queue')) {
            $this->line("{$concerns->count()} concern(s) listed. Nothing was changed. Use --queue to queue their analysis.");

            return self::SUCCESS;
        }

        $concerns->each(fn (Concern $c) => ClassifyConcern::dispatch($c->concern_id));
        $this->info("Queued {$concerns->count()} analysis job(s). A queue worker must be running to process them.");

        return self::SUCCESS;
    }
}
