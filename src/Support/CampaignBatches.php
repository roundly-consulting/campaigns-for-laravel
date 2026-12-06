<?php

declare(strict_types=1);

namespace RoundlyConsulting\Campaigns\Support;

use Illuminate\Bus\Batch;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Bus;
use RoundlyConsulting\Campaigns\Actions\FinishCampaignAction;
use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;

/**
 * @internal the campaign ↔ job-batch link the actions, the manager and the handle share
 */
final readonly class CampaignBatches
{
    public function __construct(
        private Container $container,
    ) {}

    /**
     * Open the campaign's (empty) job batch on the sending queue. Once every job ran — failed
     * ones included — the campaign ends Completed (or Failed when nothing got through). A
     * failing job alone ends nothing: the others keep sending and the campaign stays
     * cancellable.
     */
    public function open(Campaign $campaign): Batch
    {
        // The callbacks are serialised into the batch and run in whichever process finishes
        // it, so they capture a plain snapshot and resolve the action there — never `$this`.
        $snapshot = clone $campaign;

        return Bus::batch([])
            // A batch pushes every job it is given onto its own queue (a job's `$queue` is
            // overridden), so the batch is opened on the sending queue the deliveries run on.
            ->onQueue($this->container->make(CampaignSettings::class)->sendingQueue())
            ->finally(static function (Batch $batch) use ($snapshot): void {
                $snapshot->batch = $batch->id;

                app(FinishCampaignAction::class)->execute($snapshot);
            })
            ->allowFailures()
            ->dispatch();
    }

    /**
     * Delete the campaign's batch when it never got a job, so no unfinished empty batch is
     * left for `queue:prune-batches` to skip forever.
     */
    public function deleteIfEmpty(Campaign $campaign): void
    {
        $batch = $this->find($campaign);

        if ($batch instanceof Batch && $batch->totalJobs === 0) {
            $batch->delete();
        }
    }

    public function find(Campaign $campaign): ?Batch
    {
        if ($campaign->batch === null) {
            return null;
        }

        /** @var BatchRepository $batches */
        $batches = $this->container->make(BatchRepository::class);

        return $batches->find($campaign->batch);
    }

    /**
     * Fill the campaign's live counters in (in place, not saved). Deliveries come from the
     * recipients' recorded outcomes, so a failure is never counted as sent; a job that failed
     * outright (it threw, timed out, ran out of attempts) recorded nothing, so the batch's
     * failed-job count is added to `failed`.
     *
     * A store that does not hold the recipients — the in-memory store in another process —
     * leaves the batch as the only source: there a job that recorded a failure cannot be told
     * from a delivery.
     */
    public function syncProgress(Campaign $campaign, CampaignStore $store): Campaign
    {
        $batch = $this->find($campaign);
        $counts = $store->countRecipients($campaign->uuid);
        $progress = $campaign->progress;

        if ($counts->total === 0 && $batch instanceof Batch && $batch->totalJobs > 0) {
            $progress->total = $batch->totalJobs;
            $progress->sent = $batch->processedJobs();
            $progress->failed = $batch->failedJobs;
        } else {
            $progress->total = $counts->total;
            $progress->sent = $counts->processed;
            // A retried job can leave the batch's failed count behind; never exceed what is left.
            $progress->failed = min($counts->failed + ($batch->failedJobs ?? 0), $counts->total - $counts->processed);
        }

        $progress->pending = $progress->remaining();

        return $campaign;
    }
}
