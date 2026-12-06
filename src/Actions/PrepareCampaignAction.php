<?php

declare(strict_types=1);

namespace RoundlyConsulting\Campaigns\Actions;

use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\CampaignProgress;
use RoundlyConsulting\Campaigns\CampaignRecipient;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;
use RoundlyConsulting\Campaigns\Enums\CampaignStatus;
use RoundlyConsulting\Campaigns\Exceptions\CampaignAlreadyExists;
use RoundlyConsulting\Campaigns\Models\CampaignRecord;
use RoundlyConsulting\Campaigns\Support\CampaignBatches;
use Throwable;

/**
 * Store a campaign and its recipients, open its (empty) job batch and move it to Pending,
 * firing CampaignPrepared once the recipients are in place, all in one transaction. Nothing
 * is sent until the campaign is started.
 *
 * The campaign's lifecycle fields start fresh (status Created, no timestamps, no batch).
 * Recipients are scoped to the campaign: one that belongs to another campaign is added as a
 * copy with a new uuid, never moved. A uuid another campaign already holds is refused —
 * preparing never overwrites (or re-sends) an existing campaign.
 */
final readonly class PrepareCampaignAction
{
    public function __construct(
        private CampaignStore $store,
        private ChangeCampaignStatusAction $changeStatus,
        private CampaignBatches $batches,
    ) {}

    /**
     * @param  iterable<CampaignRecipient>  $recipients
     *
     * @throws CampaignAlreadyExists when another campaign already holds the uuid
     */
    public function execute(Campaign $campaign, iterable $recipients = []): Campaign
    {
        $campaign = clone $campaign;
        $campaign->progress = new CampaignProgress;
        $campaign->startedAt = null;
        $campaign->endedAt = null;
        $campaign->batch = null;

        $recipients = CampaignRecipient::scopeAll($recipients, $campaign->uuid);

        // The batch is opened before anything is stored: a batch that cannot be opened (no
        // `job_batches` table, say) leaves no half-prepared campaign holding the uuid.
        $batch = $this->batches->open($campaign);
        $campaign->batch = $batch->id;

        // One transaction: a recipient the database refuses, or a CampaignPrepared listener
        // that throws, leaves no half-prepared campaign holding the uuid.
        try {
            return (new CampaignRecord)->getConnection()->transaction(function () use ($campaign, $recipients): Campaign {
                if (! $this->store->insert($campaign)) {
                    throw CampaignAlreadyExists::withUuid($campaign->uuid);
                }

                if ($recipients !== []) {
                    $this->store->saveRecipients($campaign->uuid, $recipients);
                }

                return $this->changeStatus->execute($campaign, CampaignStatus::Pending);
            });
        } catch (Throwable $e) {
            $batch->delete();

            throw $e;
        }
    }
}
