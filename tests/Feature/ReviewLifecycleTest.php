<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Campaigns\Actions\FinishCampaignAction;
use RoundlyConsulting\Campaigns\Actions\StartCampaignAction;
use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;
use RoundlyConsulting\Campaigns\Enums\CampaignStatus;
use RoundlyConsulting\Campaigns\Events\CampaignCancelled;
use RoundlyConsulting\Campaigns\Events\CampaignPrepared;
use RoundlyConsulting\Campaigns\Events\CampaignStarted;
use RoundlyConsulting\Campaigns\Exceptions\CampaignAlreadyExists;
use RoundlyConsulting\Campaigns\Facades\Campaigns;
use RoundlyConsulting\Campaigns\Models\CampaignRecipientRecord;
use RoundlyConsulting\Campaigns\Models\CampaignRecord;
use RoundlyConsulting\Campaigns\Stores\DatabaseCampaignStore;
use RoundlyConsulting\Campaigns\Support\CampaignBatches;
use RoundlyConsulting\Campaigns\Tests\Fixtures\InterleavingStore;

/**
 * Lifecycle regressions from the 2026-12 dual review (w7c, A1–A15 / B1–B18).
 * Each one failed against the code before its fix.
 */
const LIFECYCLE_UUID = '3b0f6c2e-1f4a-4d6b-9c1e-7a2b5d8e9f01';

// A2 / B10 / A9 (prepare)

it('leaves nothing behind when preparing fails half way', function (): void {
    fakeBus();
    useStore(DatabaseCampaignStore::class);
    Event::listen(CampaignPrepared::class, fn () => throw new RuntimeException('listener failed'));

    expect(fn () => Campaigns::create('S', 'B')->uuid(LIFECYCLE_UUID)->to(['a@a.tld', 'b@b.tld'])->prepare())
        ->toThrow(RuntimeException::class, 'listener failed')
        ->and(CampaignRecord::withTrashed()->count())->toBe(0)
        ->and(CampaignRecipientRecord::withTrashed()->count())->toBe(0);

    Event::forget(CampaignPrepared::class);
    $campaign = Campaigns::create('S', 'B')->uuid(LIFECYCLE_UUID)->to('c@c.tld')->prepare();

    expect($campaign->progress->status)->toBe(CampaignStatus::Pending)
        ->and(Campaigns::campaign($campaign)->recipients())->toHaveCount(1);
});

// A5 (orphans)

it('frees a force-deleted uuid without the old recipients', function (): void {
    fakeBus();
    useStore(DatabaseCampaignStore::class);
    Campaigns::create('S', 'B')->uuid(LIFECYCLE_UUID)->to(['a@a.tld', 'b@b.tld'])->prepare();

    CampaignRecord::query()->where('uuid', LIFECYCLE_UUID)->firstOrFail()->forceDelete();
    $campaign = Campaigns::create('S', 'B')->uuid(LIFECYCLE_UUID)->to('c@c.tld')->dispatch();

    expect(Campaigns::campaign($campaign)->recipients()->pluck('reachableAt')->all())->toBe(['c@c.tld'])
        ->and(Campaigns::campaign($campaign)->batch()->added)->toHaveCount(1);
});

it('keeps the uuid taken when only the campaign row was deleted', function (): void {
    fakeBus();
    useStore(DatabaseCampaignStore::class);
    Campaigns::create('S', 'B')->uuid(LIFECYCLE_UUID)->to('a@a.tld')->prepare();

    DB::table('campaigns')->where('uuid', LIFECYCLE_UUID)->delete();

    expect(fn () => Campaigns::create('S', 'B')->uuid(LIFECYCLE_UUID)->to('c@c.tld')->prepare())
        ->toThrow(CampaignAlreadyExists::class);
});

// A9 / B2 (start)

it('moves a start that failed before queueing back to Pending', function (string $store): void {
    fakeBus();
    useStore($store);
    $campaign = Campaigns::create('S', 'B')->to('a@a.tld')->prepare();
    Event::listen(CampaignStarted::class, fn () => throw new RuntimeException('listener failed'));

    expect(fn () => Campaigns::start($campaign->uuid))->toThrow(RuntimeException::class, 'listener failed');

    $stored = Campaigns::find($campaign->uuid);
    expect($stored->progress->status)->toBe(CampaignStatus::Pending)
        ->and($stored->startedAt)->toBeNull();

    Event::forget(CampaignStarted::class);
    expect(Campaigns::start($campaign->uuid)->progress->status)->toBe(CampaignStatus::Processing)
        ->and(Campaigns::campaign($campaign)->batch()->added)->toHaveCount(1);
})->with('stores');

// A6 (cancel order)

it('ends Canceled when the batch finishes as it is cancelled', function (string $store): void {
    fakeBus();
    useStore($store);
    $campaign = Campaigns::create('S', 'B')->to('a@a.tld')->dispatch();
    $inner = app(CampaignStore::class);

    // The batch's `finally` runs the moment the batch reads cancelled: right after cancel()
    // cancelled it, before the status write (the window the old order left open).
    app()->instance(CampaignStore::class, new InterleavingStore($inner, 2, function () use ($inner, $campaign): void {
        $current = $inner->find($campaign->uuid);

        if (app(CampaignBatches::class)->find($current)?->cancelled()) {
            app(FinishCampaignAction::class)->execute($current);
        }
    }));
    Event::fake([CampaignCancelled::class]);

    expect(Campaigns::cancel($campaign->uuid)->progress->status)->toBe(CampaignStatus::Canceled);
    Event::assertDispatchedTimes(CampaignCancelled::class, 1);
})->with('stores');

// B12 (cancel loses to a start)

it('cancels a campaign another process started meanwhile', function (string $store): void {
    fakeBus();
    useStore($store);
    $campaign = Campaigns::create('S', 'B')->to('a@a.tld')->prepare();
    $inner = app(CampaignStore::class);

    app()->instance(CampaignStore::class, new InterleavingStore(
        $inner,
        2,
        fn () => app(StartCampaignAction::class)->execute($campaign->uuid),
    ));

    expect(Campaigns::cancel($campaign->uuid)->progress->status)->toBe(CampaignStatus::Canceled)
        ->and(Campaigns::campaign($campaign)->batch()->cancelled())->toBeTrue();
})->with('stores');

// B18 + A8 (batches)

it('deletes the empty batch of a campaign cancelled while Pending', function (): void {
    useDatabaseQueue();
    useStore(DatabaseCampaignStore::class);
    $campaign = Campaigns::create('S', 'B')->to('a@a.tld')->prepare();

    Campaigns::cancel($campaign->uuid);

    expect(DB::table('job_batches')->count())->toBe(0);
});

it('deletes the empty batch of a campaign started with nobody to send to', function (): void {
    useDatabaseQueue();
    useStore(DatabaseCampaignStore::class);
    $campaign = Campaigns::create('S', 'B')->prepare();

    expect(Campaigns::start($campaign->uuid)->progress->status)->toBe(CampaignStatus::Completed)
        ->and(DB::table('job_batches')->count())->toBe(0);
});

it('opens a fresh batch when the prepared one was pruned', function (): void {
    useDatabaseQueue();
    useStore(DatabaseCampaignStore::class);
    $campaign = Campaigns::create('S', 'B')->from('shop@shop.tld')->to('a@a.tld')->prepare();
    DB::table('job_batches')->delete();

    Campaigns::start($campaign->uuid);
    workQueue();

    $stored = Campaigns::find($campaign->uuid);
    expect($stored->progress->status)->toBe(CampaignStatus::Completed)
        ->and($stored->progress->sent)->toBe(1)
        ->and($stored->batch)->not->toBe($campaign->batch);
});

// B13 (self-heal)

it('finishes a Processing campaign whose batch already finished', function (): void {
    useDatabaseQueue();
    useStore(DatabaseCampaignStore::class);
    $campaign = Campaigns::create('S', 'B')->from('shop@shop.tld')->to('a@a.tld')->dispatch();
    workQueue();

    // The batch's `finally` failed (a database blip): the campaign stayed Processing.
    CampaignRecord::query()->where('uuid', $campaign->uuid)->update(['status' => CampaignStatus::Processing, 'ended_at' => null]);

    expect(Campaigns::find($campaign->uuid)->progress->status)->toBe(CampaignStatus::Completed)
        ->and(Campaigns::all()->first()->progress->status)->toBe(CampaignStatus::Completed);
});

// B11 (uuid case)

it('keeps a campaign uuid in lower case on every store', function (string $store): void {
    fakeBus();
    useStore($store);
    $upper = strtoupper(LIFECYCLE_UUID);

    $campaign = Campaigns::create('S', 'B')->uuid($upper)->to('a@a.tld')->prepare();
    $mine = new Campaign(uuid: $upper, subject: 'S', content: 'B', fromName: '', fromAddress: '');
    $recipient = Campaigns::campaign($campaign)->recipients()->first();

    expect($campaign->uuid)->toBe(LIFECYCLE_UUID)
        ->and($mine->uuid)->toBe(LIFECYCLE_UUID)
        ->and(Campaigns::campaign($mine)->markProcessed($recipient)->hasBeenProcessed)->toBeTrue();
})->with('stores');

it('keeps a uuid that is not a UUID as given', function (): void {
    expect((new Campaign(uuid: 'My-Key', subject: 'S', content: 'B', fromName: '', fromAddress: ''))->uuid)->toBe('My-Key');
});
