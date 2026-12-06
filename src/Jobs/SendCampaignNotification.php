<?php

declare(strict_types=1);

namespace RoundlyConsulting\Campaigns\Jobs;

use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\CampaignManager;
use RoundlyConsulting\Campaigns\CampaignRecipient;
use RoundlyConsulting\Campaigns\Contracts\ProcessesCampaignRecipient;
use RoundlyConsulting\Campaigns\Exceptions\CampaignException;
use RoundlyConsulting\Campaigns\Exceptions\RecipientHasNoAddress;
use RoundlyConsulting\Campaigns\Jobs\Concerns\SkipsHandledRecipients;
use RoundlyConsulting\Campaigns\Notifications\CampaignNotification;
use RoundlyConsulting\Campaigns\Support\CampaignsConfig;
use RoundlyConsulting\Campaigns\Support\CampaignSettings;
use Throwable;

/**
 * Delivers a campaign to a recipient through a host-configured Notification class.
 *
 * The notification class is read from `campaigns.notification` and is constructed
 * with the campaign so it can render channel-specific content. The recipient is
 * resolved to an on-demand notifiable routed on `campaigns.notification-channel`; a model
 * recipient without a `reachableAt` is recorded as failed (RecipientHasNoAddress), and so is
 * one the notification sends nothing to (its `via()` doesn't list the channel). On the `slack`
 * channel a URL address must be a `https://hooks.slack.com/` webhook: recipient addresses can
 * be user data, and any other URL would make the worker POST to it.
 *
 * It runs once (`$tries = 1`) and skips a recipient already delivered or a cancelled
 * campaign, so a redelivered job never notifies twice.
 */
final class SendCampaignNotification implements ProcessesCampaignRecipient, ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels, SkipsHandledRecipients;

    public int $tries = 1;

    public function __construct(public Campaign $campaign, public CampaignRecipient $recipient)
    {
        $this->queue = app(CampaignSettings::class)->sendingQueue();
    }

    public function handle(CampaignManager $campaigns): void
    {
        if ($this->alreadyHandled($this->campaign, $this->recipient)) {
            return;
        }

        try {
            $channel = app(CampaignSettings::class)->notificationChannel();

            $address = $this->recipient->reachableAt ?? throw RecipientHasNoAddress::for($this->recipient);

            if ($channel === 'slack' && str_contains($address, '://') && ! str_starts_with($address, 'https://hooks.slack.com/')) {
                throw new CampaignException("Slack recipient routes must be https://hooks.slack.com/ webhook URLs; [{$address}] is not one.");
            }

            $notifiable = NotificationFacade::route($channel, $address);
            $notification = $this->resolveNotification();

            $channels = method_exists($notification, 'via') ? (array) $notification->via($notifiable) : [];

            if (! in_array($channel, $channels, true)) {
                throw new CampaignException("The notification sends nothing on the [{$channel}] channel.");
            }

            $notifiable->notify($notification);
        } catch (Throwable $e) {
            $campaigns->campaign($this->campaign)->markFailed($this->recipient, $e->getMessage());

            return;
        }

        // Outside the `try`: the notification went out, so a failure recording it fails the
        // job instead of marking a delivery failed.
        $campaigns->campaign($this->campaign)->markProcessed($this->recipient);
    }

    private function resolveNotification(): CampaignNotification
    {
        $class = CampaignsConfig::notification();

        if ($class === null) {
            throw new CampaignException(
                'Set the [campaigns.notification] config to a CampaignNotification class before using SendCampaignNotification.'
            );
        }

        return new $class($this->campaign, $this->recipient);
    }
}
