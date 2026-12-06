<?php

declare(strict_types=1);

namespace RoundlyConsulting\Campaigns\Jobs\Concerns;

use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\CampaignRecipient;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;
use RoundlyConsulting\Campaigns\Enums\CampaignStatus;

/**
 * @internal the guard both shipped delivery jobs run before they send
 */
trait SkipsHandledRecipients
{
    /**
     * Whether this delivery must not run: its batch was cancelled, the store holds the
     * campaign as Canceled (a cancel that landed before the batch existed), or the store holds
     * the recipient as already delivered (a job run a second time, a redelivered message).
     */
    private function alreadyHandled(Campaign $campaign, CampaignRecipient $recipient): bool
    {
        if ($this->batch()?->cancelled()) {
            return true;
        }

        $store = app(CampaignStore::class);

        if ($store->find($campaign->uuid)?->progress->status === CampaignStatus::Canceled) {
            return true;
        }

        return $store->findRecipient($campaign->uuid, $recipient->uuid)?->hasBeenProcessed === true;
    }
}
