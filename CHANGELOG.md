# Changelog

All notable changes to `campaigns-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.1.1 - 2026-12-16

### Fixed

- `CampaignsFake`: a started campaign with nobody to send to ends Completed (with `endedAt`), as
  the real start does, and the assertions match uuids in any case.
- Preparing is one transaction: a recipient the database refuses or a `CampaignPrepared` listener
  that throws leaves no half-prepared campaign holding the uuid, and the opened batch is deleted.
- A start that fails before its jobs are queued (a `CampaignStarted` listener, the recipients
  read) moves the campaign back to Pending instead of stranding it in Processing.
- A start whose prepared batch was pruned opens a fresh one instead of queueing nothing.
- Cancel moves the campaign to Canceled before it cancels the batch, so the batch's `finally` can
  no longer end it Completed; a cancel that loses to a concurrent start retries and cancels the
  batch that start opened.
- A campaign cancelled while Pending, or started with nobody to send to, deletes its empty batch
  instead of leaving an unfinished `job_batches` row.
- `find()` / `all()` end a Processing campaign whose batch already finished (its `finally`
  failed).
- Force-deleting a `CampaignRecord` deletes its recipients, and recipient rows still keyed to a
  uuid keep it taken, so a campaign prepared under a reused uuid never mails the old recipients.
- A UUID-shaped campaign uuid is lower-cased once, so every store keys it the same way.
- The delivery jobs run once (`$tries = 1`) and skip a recipient already delivered or a campaign
  already Canceled, so a redelivered job never sends twice.
- A delivered recipient stays processed when recording it fails (a `RecipientProcessed` listener
  throws): the job fails instead of marking the recipient failed and firing `RecipientFailed`.
- A failure reason is stored cut to 60 000 bytes on a character boundary (MySQL `text` would
  refuse a longer one and leave no outcome); `RecipientFailed` carries the full text.
- `SendCampaignNotification` records the recipient failed when the notification's `via()` doesn't
  list the routed channel, instead of counting a send that never happened.
- On the `slack` channel, a URL recipient address must be a `https://hooks.slack.com/` webhook;
  any other URL is recorded failed without a request (recipient addresses can be user data).

## 2.1.0 - 2026-11-15

### Added

- Model recipients: a recipient can stand for a host model (a `User`, a `Member`) instead of, or
  as well as, an address. `CampaignRecipient::forModel($model, $name, ?$reachableAt, ?$meta)`, new
  constructor arguments `recipientType` / `recipientId` (the morph type and key) and `meta`, plus
  `hasModel()`, `isFor($model)` and `model()` to resolve it in a delivery job.
- Optional `meta` on recipients: host data stored and handed back, never read by the package.
- `CampaignRecipientRecord::recipient()` (`MorphTo`) and `meta` (array cast); the database store
  persists and reads back the model and meta.
- `campaigns.recipients.key-type` (`CAMPAIGNS_RECIPIENT_KEY_TYPE`, default `bigint`): the key type
  of recipient models, which shapes the new `recipient_id` column (`bigint`, `uuid` or `ulid`).
- `Campaigns::fake()`: `assertRecipientProcessed()` and `assertRecipientFailed()` accept a model
  and match the recipient standing for it.
- `CampaignRecipientRecordFactory::forModel($model, $withAddress = false)`.
- `RecipientHasNoAddress`: `SendCampaignEmail` and `SendCampaignNotification` record a model
  recipient without an address as failed with this reason.

### Changed

- `CampaignRecipient::$reachableAt` is `?string`: it may be null for a model recipient. It stays
  required (`InvalidArgumentException`) for a recipient without a model. Code that reads it from
  address-only campaigns behaves as before; static analysis may ask you to handle `null`.
- `PendingCampaign::to()` de-duplicates a model recipient by its model instead of its address.

### Upgrade

- With `DatabaseCampaignStore`: set `CAMPAIGNS_RECIPIENT_KEY_TYPE` first if your recipient models
  use uuid or ulid keys, then publish and run the new migration:
  `php artisan vendor:publish --tag=campaigns-migrations` and `php artisan migrate`. It adds
  nullable `recipient_type` / `recipient_id` (indexed together) and `meta` (json) to
  `campaign_recipients` and makes `reachable_at` nullable. Existing rows are unchanged.
- The in-memory store needs no changes. Jobs queued on 2.0 still run after the upgrade.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.0.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — contacts `^1.1.1`, enums `^1.1.0`, options
  `^1.1.0`, package-toolkit `^1.3.0`; dev: testing `^1.2.1`.
- Maintenance: `composer.json` `homepage` and `support.docs` link to the package documentation.
- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Send a campaign to many recipients on Laravel queues and job batches with the fluent
  `Campaigns::create()->from()->to()->dispatch()` builder.
- Live progress (`sent`, `failed`, `percentage()`, `remaining()`, `isComplete()`) and
  `Campaigns::cancel()`.
- Swappable per-recipient delivery job: `SendCampaignEmail` by default, `SendCampaignNotification`
  for any Laravel notification channel, or your own job for SMS or push.
- Storage-agnostic stores: in-memory out of the box, or an opt-in database-backed store.
- `CampaignStatus` enum and `Campaign`, `CampaignProgress` and `CampaignRecipient` value objects.
- Events for campaign prepare, start and completion, and per-recipient success or failure.
- `campaigns:list` and `campaigns:cancel` Artisan commands.
- Recipient resolution from contact records or any contact owner, with `onlyVerified()` and
  `viaContactType()`, built on contacts-for-laravel.
- Typed, database-backed send defaults, built on options-for-laravel.
- `Campaigns::start()`, `Campaigns::prepare(Campaign, $recipients)`, `Campaigns::all()` and
  `Campaigns::settings()`.
- `Campaigns::campaign($uuid)` handle: `progress()`, `recipients()`, `recipient()`, `batch()`,
  `start()`, `cancel()`, `markProcessed()`, `markFailed()` — scoped to its campaign.
- Actions for every write: `PrepareCampaignAction`, `StartCampaignAction`,
  `CancelCampaignAction`, `MarkRecipientProcessedAction`, `MarkRecipientFailedAction`.
- `Campaigns::fake()` with `assertCreated`, `assertDispatched`, `assertStarted`,
  `assertCancelled`, `assertRecipientProcessed`, `assertRecipientFailed` and an
  `assertNothing*` for each.
- A recipients listing on the storage contract, and `CampaignRecipient::$campaignUuid`.
- `CampaignProgress::$failed`, and `insert()`, `saveIfStatus()` and `countRecipients()` on the
  storage contract.
- `CampaignAlreadyExists`, thrown when a campaign is prepared under a uuid that is taken.

### Changed

- The storage contract `Managers\Manager` is now `Contracts\CampaignStore` (persistence only);
  `InMemoryManager` / `DatabaseManager` are `Stores\InMemoryCampaignStore` /
  `Stores\DatabaseCampaignStore`, and the config key `campaigns.manager` is `campaigns.store`
  (env `CAMPAIGNS_STORE`).
- `Campaigns::each()` is replaced by `Campaigns::all()`, and `Campaigns::manager()` is removed.
- `Campaigns::cancel()` returns the campaign.
- Delivery jobs receive the `CampaignManager`:
  `ProcessesCampaignRecipient::handle(CampaignManager $campaigns)`, recording outcomes with
  `$campaigns->campaign($campaign)->markProcessed()` / `->markFailed()`.
- `CampaignPrepared` fires once the recipients are stored.
- `campaigns:cancel` warns instead of reporting success for a campaign that already ended.
- Per-recipient jobs run on `sending-queue`; the `batch-queue` config key, the
  `DefaultBatchQueue` option and `CampaignSettings::batchQueue()` are removed (a batch pushes
  all of its jobs onto one queue, so it had nothing of its own to apply to).
- A campaign ends `Failed` only when not one delivery got through; otherwise it completes.
- The in-memory store lives for one request or queued job (bound scoped).

### Fixed

- A cancelled campaign no longer turns `Completed` when its batch finishes.
- Starting a campaign that is already sending no longer queues every recipient again.
- Progress now reports the recipient total while a campaign is sending (it read 0 until the
  batch finished).
- Adding another campaign's recipient no longer moves it out of that campaign on the
  database store.
- A recipient of one campaign can no longer be marked processed or failed through another.
- A campaign without a sender no longer fails every email: it sends from the mailer's
  global `mail.from`.
- Two processes starting the same campaign at once no longer send it twice.
- `sending-queue` (and the `DefaultSendingQueue` option) now decides the queue the delivery
  jobs run on; they used to land on the batch queue.
- One failing delivery job no longer ends the campaign as `Failed` while the rest keep
  sending, and the campaign can still be cancelled.
- A campaign with no recipients (or every owner filtered out) completes instead of staying
  `Processing` forever.
- Failed deliveries are no longer counted as sent.
- Preparing a campaign under an existing uuid no longer overwrites and re-sends it.
- The database store keeps a recipient added to two campaigns in both, like the in-memory
  store.
- `->to()` no longer adds the same address twice.
- The in-memory store no longer grows (and leaks campaigns between jobs) for a queue
  worker's lifetime.
