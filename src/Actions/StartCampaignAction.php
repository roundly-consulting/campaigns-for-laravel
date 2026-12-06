<?php

declare(strict_types=1);

namespace RoundlyConsulting\Campaigns\Actions;

use Illuminate\Bus\Batch;
use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\CampaignRecipient;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;
use RoundlyConsulting\Campaigns\Contracts\ProcessesCampaignRecipient;
use RoundlyConsulting\Campaigns\Enums\CampaignStatus;
use RoundlyConsulting\Campaigns\Exceptions\CampaignNotFound;
use RoundlyConsulting\Campaigns\Exceptions\InvalidCampaignTransition;
use RoundlyConsulting\Campaigns\Support\CampaignBatches;
use RoundlyConsulting\Campaigns\Support\CampaignsConfig;
use Throwable;

/**
 * Start sending a prepared campaign: move it to Processing (CampaignStarted) and queue one
 * `campaigns.process-recipient-job` per recipient into its batch. A campaign with no
 * recipients completes at once (CampaignCompleted).
 *
 * Only a Pending campaign starts. Starting one that is already sending (or finished) throws
 * instead of queueing every recipient a second time — also when two processes start it at
 * once: the status move is atomic, and only its winner queues the recipients.
 */
final readonly class StartCampaignAction
{
    public function __construct(
        private CampaignStore $store,
        private ChangeCampaignStatusAction $changeStatus,
        private FinishCampaignAction $finish,
        private CampaignBatches $batches,
    ) {}

    /**
     * @throws CampaignNotFound
     * @throws InvalidCampaignTransition
     */
    public function execute(Campaign|string $campaign): Campaign
    {
        $uuid = $campaign instanceof Campaign ? $campaign->uuid : $campaign;
        $campaign = $this->store->find($uuid) ?? throw CampaignNotFound::withUuid($uuid);

        if ($campaign->progress->status !== CampaignStatus::Pending) {
            throw InvalidCampaignTransition::cannotStart($campaign);
        }

        // Resolved before the status moves, so a misconfigured job class throws while the
        // campaign is still Pending instead of stranding it in Processing.
        $job = CampaignsConfig::recipientJob();

        // Processing first: on a sync queue the jobs run — and the batch finishes — inside add().
        // `from: Pending` makes the move a compare-and-set, so of two starts racing past the
        // check above only one gets here; the other throws instead of queueing every recipient
        // a second time.
        [$campaign, $moved] = $this->changeStatus->transition($campaign, CampaignStatus::Processing, from: CampaignStatus::Pending);

        // Until the jobs are in the batch, a failure (a CampaignStarted listener, the recipients
        // read, the batch) moves the campaign back to Pending: nothing was queued, so it must
        // stay startable instead of sitting in Processing with nothing to finish it.
        try {
            if ($moved) {
                $this->changeStatus->announce($campaign);
            }

            $jobs = $this->store->recipients($uuid)
                ->map(static fn (CampaignRecipient $recipient): ProcessesCampaignRecipient => new $job($campaign, $recipient))
                ->all();

            // Nobody to send to (none added, or every owner filtered out): an empty batch never
            // finishes, so the campaign completes here instead of staying Processing forever,
            // and its empty batch goes.
            if ($jobs === []) {
                $finished = $this->finish->execute($campaign);
                $this->batches->deleteIfEmpty($finished);

                return $finished;
            }

            $batch = $this->batches->find($campaign) ?? $this->openFresh($campaign);
        } catch (Throwable $e) {
            if ($moved) {
                $this->revert($uuid);
            }

            throw $e;
        }

        $batch->add($jobs);

        return $this->batches->syncProgress($this->reread($campaign), $this->store);
    }

    /**
     * The prepared batch is gone (`queue:prune-batches --unfinished`, a manual cleanup): open a
     * fresh one, so the jobs are queued instead of silently dropped.
     */
    private function openFresh(Campaign $campaign): Batch
    {
        $batch = $this->batches->open($campaign);
        $campaign->batch = $batch->id;
        $this->store->saveIfStatus($campaign, CampaignStatus::Processing);

        return $batch;
    }

    /**
     * Back to Pending, unless another process moved the campaign on meanwhile (a cancel).
     */
    private function revert(string $uuid): void
    {
        $current = $this->store->find($uuid);

        if ($current?->progress->status !== CampaignStatus::Processing) {
            return;
        }

        $current->progress->status = CampaignStatus::Pending;
        $current->startedAt = null;
        $this->store->saveIfStatus($current, CampaignStatus::Processing);
    }

    /**
     * On a sync queue the batch may already have finished inside add(), so the stored
     * campaign can be ahead of the one in hand.
     */
    private function reread(Campaign $campaign): Campaign
    {
        return $this->store->find($campaign->uuid) ?? $campaign;
    }
}
