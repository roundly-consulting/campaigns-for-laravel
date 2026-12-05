<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Campaigns\Campaign;
use RoundlyConsulting\Campaigns\CampaignProgress;
use RoundlyConsulting\Campaigns\CampaignRecipient;
use RoundlyConsulting\Campaigns\Contracts\CampaignStore;
use RoundlyConsulting\Campaigns\Enums\CampaignStatus;
use RoundlyConsulting\Campaigns\Exceptions\CampaignAlreadyExists;
use RoundlyConsulting\Campaigns\Exceptions\CampaignNotFound;
use RoundlyConsulting\Campaigns\Exceptions\InvalidCampaignTransition;
use RoundlyConsulting\Campaigns\Exceptions\RecipientHasNoAddress;
use RoundlyConsulting\Campaigns\Exceptions\RecipientNotFound;
use RoundlyConsulting\Campaigns\Facades\Campaigns;

/*
 * The contract fixtures the Rust twin (campaigns-for-rust-laravel) copies byte-identical: the
 * SQLite schema, the value objects' array form, every exception message and the rows of
 * `campaigns:list` / `campaigns:cancel`. Run with CAMPAIGNS_WRITE_CONTRACT=1 to rewrite them.
 */

function campaignsContract(string $name, mixed $value): void
{
    $actual = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('CAMPAIGNS_WRITE_CONTRACT') === '1') {
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** The message a throwing closure raises. */
function campaignsMessage(Closure $throws): string
{
    try {
        $throws();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new RuntimeException('Expected an exception.');
}

/**
 * The cells of an artisan table, row by row (borders and header dropped).
 *
 * @return list<list<string>>
 */
function campaignsTableRows(string $output): array
{
    $rows = [];

    foreach (explode("\n", $output) as $line) {
        if (! str_starts_with(trim($line), '|')) {
            continue;
        }

        $rows[] = array_map(trim(...), array_slice(explode('|', trim($line)), 1, -1));
    }

    return array_slice($rows, 1);
}

it('matches the schema contract fixture', function (): void {
    // The fixture is the SQLite schema the Rust twin compares against; other engines report it differently.
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The schema fixture is the SQLite dump.');
    }

    $tables = [];

    foreach (['campaigns', 'campaign_recipients'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        expect(Schema::getForeignKeys($table))->toBe([]);

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => [],
        ];
    }

    campaignsContract('schema.sqlite.json', $tables);
});

it('matches the payload contract fixture', function (): void {
    $progress = static fn (int $sent, int $failed, int $total, CampaignStatus $status): array => (new CampaignProgress(
        status: $status,
        sent: $sent,
        pending: max($total - $sent - $failed, 0),
        total: $total,
        failed: $failed,
    ))->toArray();

    $campaign = new Campaign(
        uuid: '851d62ce-9d90-475b-89f8-b14f56050dd8',
        subject: 'Spring sale',
        content: '<h1>Hi</h1>',
        fromName: 'Shop',
        fromAddress: 'shop@example.com',
        progress: new CampaignProgress(status: CampaignStatus::Completed, sent: 2, pending: 0, total: 3, failed: 1),
        startedAt: Carbon::parse('2026-01-02 03:04:05'),
        endedAt: Carbon::parse('2026-01-02 03:09:00'),
        batch: '0199f3c2-5b8d-7f3e-9a16-2d4b8e0c7f53',
    );

    // percentage() is PHP's round(sent / total * 100, 2); the list command prints it as a PHP string.
    $percentages = [];

    foreach ([...range(1, 40), 3000, 8000, 20000, 999_999] as $total) {
        foreach ($total <= 40 ? range(0, $total) : [1, 3, 7, 13, 999, 1001, $total - 1] as $sent) {
            $percentage = (new CampaignProgress(sent: $sent, total: $total))->percentage();
            $percentages[] = [$sent, $total, $percentage, (string) $percentage];
        }
    }

    campaignsContract('percentages.json', $percentages);

    campaignsContract('payloads.json', [
        'campaign' => $campaign->toArray(),
        'created_campaign' => (new Campaign(
            uuid: 'fc6aa8c0-79fa-420f-92a3-405167140616',
            subject: 'Draft',
            content: '',
            fromName: '',
            fromAddress: '',
        ))->toArray(),
        'progress' => [
            $progress(0, 0, 0, CampaignStatus::Created),
            $progress(1, 0, 3, CampaignStatus::Processing),
            $progress(2, 0, 3, CampaignStatus::Processing),
            $progress(10, 2, 33, CampaignStatus::Processing),
            $progress(2, 0, 2, CampaignStatus::Completed),
            $progress(0, 3, 3, CampaignStatus::Failed),
            $progress(1, 9, 7, CampaignStatus::Canceled),
        ],
        'recipients' => [
            (new CampaignRecipient(uuid: '00000000-0000-4000-8000-000000000001', name: 'Ann', reachableAt: 'ann@example.com'))->toArray(),
            (new CampaignRecipient(
                uuid: '00000000-0000-4000-8000-000000000002',
                name: 'Bob',
                hasBeenProcessed: true,
                campaignUuid: '851d62ce-9d90-475b-89f8-b14f56050dd8',
                recipientType: 'user',
                recipientId: 7,
                meta: ['locale' => 'sk', 'tier' => 2],
            ))->toArray(),
            (new CampaignRecipient(
                uuid: '00000000-0000-4000-8000-000000000003',
                name: 'Cyril',
                reachableAt: 'cyril@example.com',
                errorOccured: true,
                errorMessage: 'Mailbox full',
                campaignUuid: '851d62ce-9d90-475b-89f8-b14f56050dd8',
                recipientType: 'member',
                recipientId: '01JD8Z6X3M9V2Q4R5S6T7U8V9W',
            ))->toArray(),
        ],
        'statuses' => array_map(static fn (CampaignStatus $status): array => [
            'value' => $status->value,
            'label' => $status->label(),
            'terminal' => $status->isTerminal(),
        ], CampaignStatus::cases()),
    ]);
});

it('matches the message contract fixture', function (): void {
    $campaign = new Campaign(
        uuid: '851d62ce-9d90-475b-89f8-b14f56050dd8',
        subject: 'Unit',
        content: 'Hello',
        fromName: 'Unit',
        fromAddress: 'unit@testing.tld',
        progress: new CampaignProgress(status: CampaignStatus::Processing),
    );
    $recipient = new CampaignRecipient(uuid: '00000000-0000-4000-8000-000000000009', name: 'Ann', recipientType: 'user', recipientId: 9);

    campaignsContract('messages.json', [
        'campaign_not_found' => CampaignNotFound::withUuid('missing-uuid')->getMessage(),
        'campaign_already_exists' => CampaignAlreadyExists::withUuid($campaign->uuid)->getMessage(),
        'cannot_start' => InvalidCampaignTransition::cannotStart($campaign)->getMessage(),
        'cannot_move' => InvalidCampaignTransition::cannotMove($campaign, CampaignStatus::Processing, CampaignStatus::Pending)->getMessage(),
        'recipient_not_found' => RecipientNotFound::inCampaign($campaign->uuid, $recipient->uuid)->getMessage(),
        'recipient_has_no_address' => RecipientHasNoAddress::for($recipient)->getMessage(),
        'half_a_model' => campaignsMessage(static fn () => new CampaignRecipient(uuid: 'x', name: 'x', reachableAt: 'x@example.com', recipientType: 'user')),
        'no_address' => campaignsMessage(static fn () => new CampaignRecipient(uuid: 'x', name: 'x')),
        'not_a_recipient' => campaignsMessage(static fn () => CampaignRecipient::scopeAll(['x@example.com'], $campaign->uuid)),
        'invalid_recipient_input' => campaignsMessage(static fn () => Campaigns::create('s', 'c')->to([new stdClass])),
    ]);
});

it('matches the console contract fixture', function (): void {
    $store = resolve(CampaignStore::class);

    $store->save(new Campaign(
        uuid: '851d62ce-9d90-475b-89f8-b14f56050dd8',
        subject: 'Unit',
        content: 'Hello',
        fromName: 'Unit Testing',
        fromAddress: 'unit@testing.tld',
    ));
    $store->save(new Campaign(
        uuid: 'fc6aa8c0-79fa-420f-92a3-405167140616',
        subject: 'Test',
        content: 'Hi',
        fromName: 'Unit Testing',
        fromAddress: 'unit@testing.tld',
        progress: new CampaignProgress(status: CampaignStatus::Processing),
        startedAt: Carbon::parse('2023-01-10 18:00'),
    ));
    $store->saveRecipients('fc6aa8c0-79fa-420f-92a3-405167140616', array_map(
        static fn (int $i): CampaignRecipient => new CampaignRecipient(
            uuid: sprintf('00000000-0000-4000-8000-%012d', $i),
            name: "Recipient {$i}",
            reachableAt: "r{$i}@testing.tld",
            hasBeenProcessed: $i <= 10,
            errorOccured: $i > 10 && $i <= 12,
        ),
        range(1, 33),
    ));
    $store->save(new Campaign(
        uuid: '5fd217ef-6815-421c-9576-a0fd123f8d6d',
        subject: 'Another one!',
        content: 'Heya',
        fromName: 'Unit Testing',
        fromAddress: 'unit@testing.tld',
        progress: new CampaignProgress(status: CampaignStatus::Completed, sent: 78, pending: 0, total: 80, failed: 2),
        startedAt: Carbon::parse('2023-01-01 05:00'),
        endedAt: Carbon::parse('2023-01-01 05:01'),
    ));

    Artisan::call('campaigns:list');
    $list = campaignsTableRows(Artisan::output());

    Artisan::call('campaigns:list', ['--offset' => 1, '--limit' => 1]);
    $page = campaignsTableRows(Artisan::output());

    Artisan::call('campaigns:cancel', ['uuid' => '5fd217ef-6815-421c-9576-a0fd123f8d6d']);
    $ended = trim(Artisan::output());

    Campaigns::fake();
    $pending = Campaigns::create('Unit', 'Hello')->uuid('3b0f8a52-6c1e-4f7a-9d2b-8e5c4a1f0d73')->to('a@example.com')->prepare();

    Artisan::call('campaigns:cancel', ['uuid' => $pending->uuid]);
    $cancelled = trim(Artisan::output());

    Artisan::call('campaigns:cancel', ['uuid' => $pending->uuid]);
    $again = trim(Artisan::output());

    $exit = Artisan::call('campaigns:cancel', ['uuid' => 'missing-uuid']);
    $missing = trim(Artisan::output());

    campaignsContract('console.json', [
        'headers' => ['ID', 'Subject', 'Sender', 'Status', 'Progress', 'Started at', 'Ended at'],
        'list' => $list,
        'page' => $page,
        'cancelled' => $cancelled,
        'already_ended' => $ended,
        'cancelled_again' => $again,
        'missing' => ['output' => $missing, 'exit' => $exit],
    ]);
});
