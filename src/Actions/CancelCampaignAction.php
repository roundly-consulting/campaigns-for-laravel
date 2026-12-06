<?php

declare(strict_types=1);

namespace RoundlyConsulting\Campaigns\Actions;

use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;
use RoundlyConsulting\Campaigns\Enums\CampaignStatus;
use RoundlyConsulting\Campaigns\Exceptions\CampaignNotFound;
use RoundlyConsulting\Campaigns\Exceptions\InvalidCampaignTransition;
use RoundlyConsulting\Campaigns\Support\CampaignBatches;

/**
 * Cancel a campaign: move it to Canceled (CampaignCancelled), then cancel its batch (queued
 * jobs skip their delivery; an empty batch is deleted). A campaign that already ended is returned unchanged.
 */
final readonly class CancelCampaignAction
{
    public function __construct(
        private CampaignStore $store,
        private ChangeCampaignStatusAction $changeStatus,
        private CampaignBatches $batches,
    ) {}

    /**
     * @throws CampaignNotFound
     * @throws InvalidCampaignTransition when other processes keep moving it
     */
    public function execute(Campaign|string $campaign): Campaign
    {
        $uuid = $campaign instanceof Campaign ? $campaign->uuid : $campaign;
        $campaign = $this->store->find($uuid) ?? throw CampaignNotFound::withUuid($uuid);

        if ($campaign->progress->status->isTerminal()) {
            return $campaign;
        }

        // Canceled first, the batch second: once the batch reads cancelled its `finally` may
        // run, and it must find the campaign already Canceled (a terminal status it leaves
        // alone) instead of ending it Completed. A start that wins the compare-and-set
        // meanwhile leaves the campaign Processing: move it again, now with a batch to cancel.
        for ($attempt = 1; ! $campaign->progress->status->isTerminal(); $attempt++) {
            if ($attempt > 5) {
                throw InvalidCampaignTransition::cannotMove($campaign, CampaignStatus::Canceled, $campaign->progress->status);
            }

            $campaign = $this->changeStatus->execute($campaign, CampaignStatus::Canceled);
        }

        if ($campaign->progress->status === CampaignStatus::Canceled) {
            $this->cancelBatch($campaign);
        }

        return $campaign;
    }

    /**
     * Cancel the batch the campaign holds now (a start may have recorded it meanwhile); an
     * empty one, which never got a job, is deleted instead.
     */
    private function cancelBatch(Campaign $campaign): void
    {
        $batch = $this->batches->find($this->store->find($campaign->uuid) ?? $campaign);

        if ($batch === null) {
            return;
        }

        if ($batch->totalJobs === 0) {
            $batch->delete();

            return;
        }

        $batch->cancel();
    }
}
