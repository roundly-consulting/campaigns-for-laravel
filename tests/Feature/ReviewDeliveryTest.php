<?php

declare(strict_types=1);

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\CampaignManager;
use RoundlyConsulting\Campaigns\CampaignRecipient;
use RoundlyConsulting\Campaigns\Events\RecipientFailed;
use RoundlyConsulting\Campaigns\Events\RecipientProcessed;
use RoundlyConsulting\Campaigns\Facades\Campaigns;
use RoundlyConsulting\Campaigns\Jobs\SendCampaignEmail;
use RoundlyConsulting\Campaigns\Jobs\SendCampaignNotification;
use RoundlyConsulting\Campaigns\Notifications\CampaignNotification;

/**
 * Delivery regressions from the 2026-12 dual review (w7c, A1–A15 / B1–B18).
 * Each one failed against the code before its fix.
 */
final class ReviewMailNotification extends CampaignNotification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->line($this->campaign->content);
    }
}

final class ReviewSlackNotification extends CampaignNotification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['slack'];
    }
}

const REVIEW_UUID = '3b0f6c2e-1f4a-4d6b-9c1e-7a2b5d8e9f01';

function reviewJob(string $class, string $reachableAt = 'jane@doe.tld'): SendCampaignEmail|SendCampaignNotification
{
    $campaign = Campaigns::prepare(
        new Campaign(uuid: REVIEW_UUID, subject: 'Subject', content: 'Hello', fromName: 'Shop', fromAddress: 'shop@shop.tld'),
        [new CampaignRecipient(uuid: '629b33c5-8160-436b-bb33-02866471cfa6', name: 'Jane', reachableAt: $reachableAt)],
    );

    $job = new $class($campaign, Campaigns::campaign($campaign)->recipient('629b33c5-8160-436b-bb33-02866471cfa6'));
    $job->withFakeBatch();

    return $job;
}

// A7 / B5, B17, A1 (jobs)

it('keeps a delivered recipient processed when a listener throws', function (): void {
    fakeBus();
    $job = reviewJob(SendCampaignEmail::class);
    $failed = 0;
    Event::listen(RecipientProcessed::class, fn () => throw new RuntimeException('listener failed'));
    Event::listen(RecipientFailed::class, function () use (&$failed): void {
        $failed++;
    });

    expect(fn () => $job->handle(resolve(CampaignManager::class)))->toThrow(RuntimeException::class, 'listener failed')
        ->and(Campaigns::campaign(REVIEW_UUID)->recipient($job->recipient->uuid)->hasBeenProcessed)->toBeTrue()
        ->and($failed)->toBe(0);
});

it('skips a recipient that was already delivered', function (): void {
    fakeBus();
    $first = reviewJob(SendCampaignEmail::class);
    $again = new SendCampaignEmail($first->campaign, clone $first->recipient);
    $again->withFakeBatch();

    $first->handle(resolve(CampaignManager::class));
    $again->handle(resolve(CampaignManager::class));

    expect(Mail::getSymfonyTransport()->messages())->toHaveCount(1);
});

it('skips the delivery of a cancelled campaign whose batch was not cancelled', function (): void {
    fakeBus();
    $job = reviewJob(SendCampaignEmail::class);
    Campaigns::cancel(REVIEW_UUID);

    $job->handle(resolve(CampaignManager::class));

    expect(Mail::getSymfonyTransport()->messages())->toHaveCount(0);
});

it('runs every delivery job once', function (): void {
    $campaign = new Campaign(uuid: REVIEW_UUID, subject: 'S', content: 'B', fromName: '', fromAddress: '');
    $recipient = new CampaignRecipient(uuid: '629b33c5-8160-436b-bb33-02866471cfa6', name: 'Jane', reachableAt: 'jane@doe.tld');

    expect((new SendCampaignEmail($campaign, $recipient))->tries)->toBe(1)
        ->and((new SendCampaignNotification($campaign, $recipient))->tries)->toBe(1);
});

// B15 (overlong reason)

it('stores a long failure reason cut on a character boundary', function (): void {
    fakeBus();
    $job = reviewJob(SendCampaignEmail::class);
    $reason = str_repeat('é', 35_000);
    $event = null;
    Event::listen(RecipientFailed::class, function (RecipientFailed $failed) use (&$event): void {
        $event = $failed->error;
    });

    Campaigns::campaign(REVIEW_UUID)->markFailed($job->recipient, $reason);
    $stored = Campaigns::campaign(REVIEW_UUID)->recipient($job->recipient->uuid)->errorMessage;

    expect(strlen((string) $stored))->toBeLessThanOrEqual(60_000)
        ->and(mb_check_encoding((string) $stored, 'UTF-8'))->toBeTrue()
        ->and($event)->toBe($reason);
});

// A12 + B3 (notification routes)

it('refuses a Slack route that is not a Slack webhook', function (): void {
    fakeBus();
    NotificationFacade::fake();
    config()->set('campaigns.notification', ReviewSlackNotification::class);
    config()->set('campaigns.notification-channel', 'slack');
    $job = reviewJob(SendCampaignNotification::class, 'https://internal.example/hook');

    $job->handle(resolve(CampaignManager::class));

    NotificationFacade::assertNothingSent();
    $stored = Campaigns::campaign(REVIEW_UUID)->recipient($job->recipient->uuid);
    expect($stored->errorOccured)->toBeTrue()
        ->and($stored->errorMessage)->toContain('hooks.slack.com');
});

it('fails a recipient the notification sends nothing to', function (): void {
    fakeBus();
    NotificationFacade::fake();
    config()->set('campaigns.notification', ReviewMailNotification::class);
    config()->set('campaigns.notification-channel', 'vonage');
    $job = reviewJob(SendCampaignNotification::class, '+421900000000');

    $job->handle(resolve(CampaignManager::class));

    NotificationFacade::assertNothingSent();
    $stored = Campaigns::campaign(REVIEW_UUID)->recipient($job->recipient->uuid);
    expect($stored->hasBeenProcessed)->toBeFalse()
        ->and($stored->errorMessage)->toBe('The notification sends nothing on the [vonage] channel.');
});
