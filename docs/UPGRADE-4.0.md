---
searchable: false
---
# Upgrade 4.0

## PHP

The minimum PHP version is now 8.4.

## Aggregates

### Aggregate Root

Method `aggregateRootId` return typehint has been changed from `AggregateRootId` to `Identifier`.

### Aggregate Root Id

`AggregateRootId` was renamed to `Identifier` and moved to the `Patchlevel\EventSourcing\Identifier` namespace.

Following classes have been moved to the `Patchlevel\EventSourcing\Identifier` namespace too:

* `CustomId`
* `CustomIdBehaviour`
* `RamseyUuidV7Behaviour`
* `Uuid`

Return typehint of `fromString` method has been changed from `self` to `static`.
All typehints of other classes `AggregateRootId` have been changed to `Identifier`.

`Patchlevel\EventSourcing\Test\IncrementalRamseyUuidFactory` has been renamed to
`Patchlevel\EventSourcing\Identifier\FakeRamseyUuidFactory`.

The `aggregateIdClass()` method of the `Patchlevel\EventSourcing\Serializer\Normalizer\IdNormalizer`
has been renamed to `identifierClass()`.

### Child Aggregate

We removed our experimental feature of child aggregates.
This was our first attempt to split aggregates into smaller parts,
but we found a better way to do this with the `Micro Aggregate` feature.

## Aggregate Repository

Typehints for the `AggregateRepository` have been changed, from `AggregateRootId` to `Identifier`.

## Command Bus

### InstantRetryCommandBus

The `InstantRetryCommandBus` now retries every command, not only commands marked with the `#[InstantRetry]` attribute.
Without the attribute, the default max retries and default exceptions of the decorator are used.
The attribute only overrides these defaults.
`AppendConditionNotMet` has also been added to the default exceptions.

If you want to retry only commands with the attribute, set the default exceptions to an empty list
and define the exceptions in the attribute instead.

before:

```php
use Patchlevel\EventSourcing\Attribute\InstantRetry;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;

/** @var CommandBus $commandBus */
$commandBus = new InstantRetryCommandBus($commandBus);

#[InstantRetry]
final class CreateProfile
{
}
```
after:

```php
use Patchlevel\EventSourcing\Attribute\InstantRetry;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;

/** @var CommandBus $commandBus */
$commandBus = new InstantRetryCommandBus($commandBus, 3, []);

#[InstantRetry(exceptions: [AggregateOutdated::class])]
final class CreateProfile
{
}
```

## Subscription

The constructor of the `DefaultSubscriptionEngine` class has been changed.

* Instead of passing a `Store` instance, you now need to pass a `MessageLoader` instance.
* Instead of passing a `RetryStrategy` instance, you now need to pass a `RetryStrategyRepository` instance.

before:

```php
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategy;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;

/**
 * @var Store $store
 * @var DoctrineSubscriptionStore $subscriptionStore
 * @var MetadataSubscriberAccessorRepository $subscriberAccessorRepository
 * @var RetryStrategy $retryStrategy
 */
$subscriptionEngine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberAccessorRepository,
    $retryStrategy,
);
```
after:

```php
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;

/**
 * @var Store $store
 * @var DoctrineSubscriptionStore $subscriptionStore
 * @var MetadataSubscriberAccessorRepository $subscriberAccessorRepository
 * @var RetryStrategy $retryStrategy
 */
$subscriptionEngine = new DefaultSubscriptionEngine(
    new GapResolverStoreMessageLoader($store),
    $subscriptionStore,
    $subscriberAccessorRepository,
    RetryStrategyRepository::withDefault($retryStrategy),
);
```
### Subscription Engine Commands

The `SubscriptionEngine` interface has been changed.
The methods `setup`, `boot`, `run`, `teardown`, `remove`, `reactivate`, `pause` and `refresh` have been replaced
by a single `execute` method that takes a command object.
The `ids` and `groups` filters, previously passed via `SubscriptionEngineCriteria`,
are now constructor parameters of the command objects.
The `SubscriptionEngineCriteria` is now only used for the `subscriptions` method.

before:

```php
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngineCriteria;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->setup(new SubscriptionEngineCriteria(ids: ['profile_1']), skipBooting: true);
$subscriptionEngine->boot(new SubscriptionEngineCriteria(ids: ['profile_1']), limit: 100);
$subscriptionEngine->run(new SubscriptionEngineCriteria(ids: ['profile_1']), limit: 100);
$subscriptionEngine->teardown(new SubscriptionEngineCriteria(ids: ['profile_1']));
$subscriptionEngine->remove(new SubscriptionEngineCriteria(ids: ['profile_1']));
$subscriptionEngine->reactivate(new SubscriptionEngineCriteria(ids: ['profile_1']));
$subscriptionEngine->pause(new SubscriptionEngineCriteria(ids: ['profile_1']));
$subscriptionEngine->refresh(new SubscriptionEngineCriteria(ids: ['profile_1']));
```
after:

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Pause;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Reactivate;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Refresh;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Remove;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Teardown;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Setup(ids: ['profile_1'], skipBooting: true));
$subscriptionEngine->execute(new Boot(ids: ['profile_1'], limit: 100));
$subscriptionEngine->execute(new Run(ids: ['profile_1'], limit: 100));
$subscriptionEngine->execute(new Teardown(ids: ['profile_1']));
$subscriptionEngine->execute(new Remove(ids: ['profile_1']));
$subscriptionEngine->execute(new Reactivate(ids: ['profile_1']));
$subscriptionEngine->execute(new Pause(ids: ['profile_1']));
$subscriptionEngine->execute(new Refresh(ids: ['profile_1']));
```
Further changes:

* The `CanRefreshSubscriptions` interface has been removed. Refresh is now part of the `SubscriptionEngine` interface via the `Refresh` command.
* `ProcessedResult` now extends `Result`, so the `execute` method always returns a `Result`. The `Boot` and `Run` commands return a `ProcessedResult`.
* The `DefaultSubscriptionEngine` accepts an optional `EventDispatcherInterface` as last constructor argument to hook into the engine with own listeners.

### SubscriberHelper and SubscriberUtil

The deprecated `Patchlevel\EventSourcing\Subscription\Subscriber\SubscriberHelper`
and the `Patchlevel\EventSourcing\Subscription\Subscriber\SubscriberUtil` trait have been removed.

If you used them inside a projector to keep the projector id and the table name in sync,
use a constant instead:

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Projector;

#[Projector(self::TABLE)]
final class HotelProjector
{
    // use a const for easier access in the projector & to keep projector id and table name in sync
    private const TABLE = 'hotel';

    public function __construct(
        private readonly Connection $db,
    ) {
    }

    /** @return list<array{id: string, name: string, guests: int}> */
    public function getHotels(): array
    {
        return $this->db->fetchAllAssociative(sprintf('SELECT id, name, guests FROM %s;', self::TABLE));
    }

    // ...
}
```
If you still need the subscriber id elsewhere, read it from the metadata instead:

```php
use Patchlevel\EventSourcing\Metadata\Subscriber\AttributeSubscriberMetadataFactory;

$metadata = (new AttributeSubscriberMetadataFactory())->metadata($subscriber::class);
$subscriberId = $metadata->id;
```
### SubscriberAccessor and RealSubscriberAccessor

The `Patchlevel\EventSourcing\Subscription\Subscriber\SubscriberAccessor` and
`Patchlevel\EventSourcing\Subscription\Subscriber\RealSubscriberAccessor` interfaces have been removed.
Use `Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessor` directly.

Accordingly, `SubscriberAccessorRepository::get()` now returns a `MetadataSubscriberAccessor|null`
instead of a `SubscriberAccessor|null`.

The deprecated methods `id()`, `group()` and `runMode()` on `MetadataSubscriberAccessor` have been removed.
Use `->metadata()->id`, `->metadata()->group` and `->metadata()->runMode` instead.

### AggregateIdArgumentResolver

The deprecated `Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\AggregateIdArgumentResolver`
has been removed. Automatically resolving the aggregate id in a stream store is not possible.
Add the aggregate id to your events instead.

### ArgumentMetadata

The subscriber argument resolver now uses `symfony/type-info` to describe argument types.

`Patchlevel\EventSourcing\Metadata\Subscriber\ArgumentMetadata` no longer carries a `string $type`
and a `bool $allowsNull` property. Instead it now has a single `Symfony\Component\TypeInfo\Type $type` property.

If you implemented a custom `ArgumentResolver`, adjust it to read the type from the new `Type` object.

### ArgumentResolver

The `resolve` method of `Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolver`
no longer receives the `Message` directly. It now receives an `ArgumentResolverContext` that bundles the
current `message`, `subscription` and `subscriber` metadata.

Before:

```php
final class CustomResolver implements ArgumentResolver
{
    public function resolve(ArgumentMetadata $argument, Message $message): mixed
    {
        return $message->header(CustomHeader::class);
    }

    // ... support()
}
```
After:

```php
final class CustomResolver implements ArgumentResolver
{
    public function resolve(ArgumentMetadata $argument, ArgumentResolverContext $context): mixed
    {
        return $context->message->header(CustomHeader::class);
    }

    // ... support()
}
```
### Custom ArgumentResolver registration

Custom argument resolvers are no longer passed to the `MetadataSubscriberAccessorRepository`.
They are now passed to the `DefaultSubscriptionEngine`, which forwards them to the message processor.

Before:

```php
$subscriberRepository = new MetadataSubscriberAccessorRepository(
    [new MySubscriber()],
    argumentResolvers: [new MyResolver()],
);

$engine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberRepository,
);
```
After:

```php
$subscriberRepository = new MetadataSubscriberAccessorRepository(
    [new MySubscriber()],
);

$engine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberRepository,
    argumentResolvers: [new MyResolver()],
);
```
The `$argumentResolvers` constructor argument of `MetadataSubscriberAccessor` has been removed as well.

### MessageLoader

The `$startIndex` argument of `Patchlevel\EventSourcing\Subscription\Engine\MessageLoader::load()`
is now nullable. If you implemented your own message loader, adjust the signature.
`null` means that there is no position yet and the loader has to start from the beginning.

before:

```php
use Patchlevel\EventSourcing\Store\Stream;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;

final class CustomMessageLoader implements MessageLoader
{
    public function load(int $startIndex, array $subscriptions): Stream
    {
        // ...
    }
}
```
after:

```php
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;

final class CustomMessageLoader implements MessageLoader
{
    public function load(int|null $startIndex, array $subscriptions): Stream
    {
        // ...
    }
}
```
### Batchable Subscriber

The `Patchlevel\EventSourcing\Subscription\Subscriber\BatchableSubscriber` interface has been removed.
Batching is now configured with attributes and the subscriber stays stateless: the data you collect
during a batch lives in a state object that the engine creates, keeps and hands back to your methods.

* `beginBatch()` becomes a `#[BatchBegin]` method that returns the state object.
* `commitBatch()` becomes a `#[BatchFlush]` method that receives the state object. The batch size is now
  configured on the attribute (`#[BatchFlush(afterMessages: 1000)]`).
* `rollbackBatch()` becomes a `#[BatchRollback]` method that receives the state object (optional).
* `forceCommit()` becomes a `#[BatchShouldFlush]` method that receives the state object (optional).
* The handler receives the state object through a parameter marked with `#[BatchState]`.

Before:

```php
use Patchlevel\EventSourcing\Subscription\Subscriber\BatchableSubscriber;

#[Projector('profile_1')]
final class MigrationSubscriber implements BatchableSubscriber
{
    /** @var array<string, string> */
    private array $nameChanged = [];

    #[Subscribe(NameChanged::class)]
    public function handleNameChanged(NameChanged $event): void
    {
        $this->nameChanged[$event->userId] = $event->name;
    }

    public function beginBatch(): void
    {
        $this->nameChanged = [];
    }

    public function commitBatch(): void
    {
        // ... persist $this->nameChanged
        $this->nameChanged = [];
    }

    public function rollbackBatch(): void
    {
    }

    public function forceCommit(): bool
    {
        return count($this->nameChanged) > 1000;
    }
}
```
After:

```php
use Patchlevel\EventSourcing\Attribute\BatchBegin;
use Patchlevel\EventSourcing\Attribute\BatchFlush;
use Patchlevel\EventSourcing\Attribute\BatchRollback;
use Patchlevel\EventSourcing\Attribute\BatchState;

final class MigrationBatch
{
    /** @var array<string, string> */
    public array $nameChanged = [];
}

#[Projector('profile_1')]
final class MigrationSubscriber
{
    #[BatchBegin]
    public function beginBatch(): MigrationBatch
    {
        return new MigrationBatch();
    }

    #[Subscribe(NameChanged::class)]
    public function handleNameChanged(
        NameChanged $event,
        #[BatchState]
        MigrationBatch $batch,
    ): void {
        $batch->nameChanged[$event->userId] = $event->name;
    }

    #[BatchFlush(afterMessages: 1000)]
    public function flush(MigrationBatch $batch): void
    {
        // ... persist $batch->nameChanged
    }

    #[BatchRollback]
    public function rollback(MigrationBatch $batch): void
    {
    }
}
```
### Parallel subscription processing

The subscription engine now processes one subscription at a time instead of driving a single shared
stream across all matching subscriptions. Each subscription is claimed individually with
`FOR UPDATE SKIP LOCKED`, read from its own position with its own event filter, processed and
committed in its own short transaction. Several `subscription:run` workers can now process different
subscriptions in true parallel: a worker that finds a subscription locked by another worker simply
skips to the next one.

This is mostly transparent, but a few contracts changed.

#### SubscriptionStore

`claim()` and `inLock()` are now mandatory parts of the `SubscriptionStore` interface, and the
separate `LockableSubscriptionStore` interface has been removed. `add()`, `update()` and `remove()` take
several subscriptions at once. Every custom store has to implement:

```php
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStats;
use Patchlevel\EventSourcing\Subscription\Subscription;

interface SubscriptionStore
{
    // ... get/find ...

    /** Count the matching subscriptions per status, without loading them. */
    public function stats(SubscriptionCriteria $criteria): SubscriptionStats;

    /**
     * Claim the subscriptions via row locks. Leave out the ones that no longer match the criteria,
     * and the ones held by another worker (SKIP LOCKED). With $wait, wait for them instead,
     * commands like pause or remove have to reach every subscription.
     *
     * @param non-empty-list<string> $ids
     *
     * @return list<Subscription>
     */
    public function claim(array $ids, SubscriptionCriteria $criteria, bool $wait = false): array;

    public function add(Subscription ...$subscriptions): void;

    public function update(Subscription ...$subscriptions): void;

    public function remove(Subscription ...$subscriptions): void;

    /**
     * @param Closure():T $closure
     *
     * @return T
     *
     * @template T
     */
    public function inLock(Closure $closure): mixed;
}
```
`find()` no longer locks the matched rows: it is now a plain, unlocked snapshot read. The locking
happens per subscription inside `claim()`.

The `SubscriptionEngine` interface has the new method `stats()` as well, a custom engine or decorator passes it on.

The `DoctrineSubscriptionStore` loads the error context and the cleanup tasks of the subscriptions from `find()`
lazily. Subscriptions that have one of them are native lazy objects, which `var_dump()` and `assertEquals()` show
without these fields until they are accessed.

#### Message limit is now per subscription

For `Run` and `Boot`, the `limit` used to cap the total number of messages across the shared stream.
Because there is no shared stream anymore, `limit` now caps the messages **per subscription**. One
`subscription:run` pass therefore processes up to `limit × number of subscriptions` messages. The
CLI default of `message-limit=100` now means "100 per subscription".
It also defines the checkpoint/lock-hold granularity: a unit of at most `limit` messages commits atomically and
releases the lock afterwards. If several subscriptions are claimed together with `subscriptionsPerClaim`, the limit
applies to the whole group. Partitions claimed together with `partitionsPerClaim` each process up to `limit`
messages, so such a group commits up to `partitionsPerClaim × limit` messages at once.

#### Error isolation

An error in one subscription no longer aborts the whole run. Transient errors
(`Doctrine\DBAL\Exception\RetryableException`, which now includes `TransactionCommitNotPossible`)
are logged and retried on the next pass without landing in `result.errors`. Any other error locks
that single subscription into status `Error` and surfaces in `result.errors`, while the remaining
subscriptions keep processing.

#### Subscription partitions

Subscribers can be split into partitions with `#[Partition]`, see the subscription docs.
A subscriber id must no longer contain `#`, it is reserved for the ids of the partitions.
The subscription table gets the columns `subscriber_id` and `partition_key`, and there is a new table
`subscriptions_inbox` (or `{table name}_inbox`). The `position` column is now nullable and a `BIGINT`,
like the `id` of the event store.
Since `subscriber_id` is not nullable, fill it before making it `NOT NULL`, otherwise the migration fails on existing rows:

```sql
ALTER TABLE subscriptions ADD subscriber_id VARCHAR(255) DEFAULT NULL;
ALTER TABLE subscriptions ADD partition_key VARCHAR(255) DEFAULT NULL;
UPDATE subscriptions SET subscriber_id = id;
ALTER TABLE subscriptions ALTER COLUMN subscriber_id SET NOT NULL;
ALTER TABLE subscriptions ALTER COLUMN position TYPE BIGINT;
ALTER TABLE subscriptions ALTER COLUMN position DROP NOT NULL;
CREATE INDEX IDX_SUBSCRIPTIONS_SUBSCRIBER_ID ON subscriptions (subscriber_id, status, last_saved_at);
CREATE INDEX IDX_SUBSCRIPTIONS_PARTITION_KEY ON subscriptions (partition_key, status);
CREATE TABLE subscriptions_inbox (subscription_id VARCHAR(255) NOT NULL, message_index BIGINT NOT NULL, PRIMARY KEY (subscription_id, message_index));
```
On MySQL and MariaDB the ids and the partition key are compared binary, so that partition keys that only differ in
case are different partitions:

```sql
ALTER TABLE subscriptions ADD subscriber_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL;
ALTER TABLE subscriptions ADD partition_key VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL;
UPDATE subscriptions SET subscriber_id = id;
ALTER TABLE subscriptions MODIFY subscriber_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
ALTER TABLE subscriptions MODIFY id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
ALTER TABLE subscriptions MODIFY position BIGINT DEFAULT NULL;
CREATE INDEX IDX_SUBSCRIPTIONS_SUBSCRIBER_ID ON subscriptions (subscriber_id, status, last_saved_at);
CREATE INDEX IDX_SUBSCRIPTIONS_PARTITION_KEY ON subscriptions (partition_key, status);
CREATE TABLE subscriptions_inbox (subscription_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, message_index BIGINT NOT NULL, PRIMARY KEY (subscription_id, message_index));
```
Adjust the table names if you configured your own.

A custom `SubscriptionStore` has to persist `partitionKey()` and `subscriberId()` and support the new
`partitions` and `pendingPartitionsOnly` criteria. To support partitions, it also has to implement the
`PartitionInboxStore` interface with `addToInbox()`, `inbox()`, `inboxStats()` and `removeIdlePartitions()`.
The inbox of a partition only holds messages after its position: updating a partition clears its inbox up to its position, removing it removes its inbox.
A store without partitions support throws `PartitionsNotSupported` as soon as a partitioned subscriber is processed.

The `ids` of `SubscriptionCriteria` now match the subscription
id or the subscriber id, so the id of a partitioned subscriber also selects its partitions.
For subscribers without partitions nothing changes, because the subscriber id is the subscription id.

#### No global ordering across subscriptions

Subscriptions are processed independently, so there is no global ordering of messages across
different subscriptions anymore (the per-subscription order is of course preserved). This was never
guaranteed before either.

## Store

### StreamStore

`StreamStore` interface was merged with `Store` interface.

### DoctrineDbalStore

`DoctrineDbalStore` has been removed in favor of `StreamDoctrineDbalStore`.
And all the associated classes:

* `Patchlevel\EventSourcing\Store\Criteria\AggregateNameCriterion`
* `Patchlevel\EventSourcing\Store\Criteria\AggregateIdCriterion`
* `Patchlevel\EventSourcing\Store\DoctrineDbalStore`
* `Patchlevel\EventSourcing\Store\DoctrineDbalStoreStream`

The methods `aggregateName()` and `aggregateId()` of the `CriteriaBuilder` have been removed too.
Filter by stream name instead, wildcards are supported.

before:

```php
use Patchlevel\EventSourcing\Store\Criteria\CriteriaBuilder;

$criteria = (new CriteriaBuilder())
    ->aggregateName('profile')
    ->aggregateId('1')
    ->build();
```
after:

```php
use Patchlevel\EventSourcing\Store\Criteria\CriteriaBuilder;

$criteria = (new CriteriaBuilder())
    ->streamName('profile-1')
    ->build();
```
For the same reason the `--aggregate` and `--aggregate-id` options of the `event-sourcing:watch` command
have been removed. Use the `--stream` option instead, e.g. `--stream="profile-*"`.

### StreamReadOnlyStore

`StreamReadOnlyStore` was been merged in `ReadOnlyStore`.

### ListenableStore

`Patchlevel\EventSourcing\Store\SubscriptionStore` has been renamed to `Patchlevel\EventSourcing\Store\ListenableStore`
to avoid confusion with `Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore`.
The methods `supportSubscription()` and `setupSubscription()` have been removed, only `wait()` is left.

The doctrine stores no longer install a postgres trigger to notify listeners about new events.
Instead, `save()` and `append()` send the `NOTIFY` themselves, so no setup is needed anymore.
If a store does not support notifications, `wait()` simply sleeps for the given timeout.
The first call of `wait()` only starts listening and returns immediately,
so events stored before that are not missed.

The trigger and the function created by previous versions are no longer used and can be dropped:

```sql
DROP TRIGGER IF EXISTS notify_trigger ON event_store;
DROP FUNCTION IF EXISTS notify_event_store();
```

### Partial index on PostgreSQL

On PostgreSQL, the `StreamDoctrineDbalStore` and `TaggableDoctrineDbalStore` now create a partial index
on `(stream, playhead) WHERE archived = false` instead of the index on `(stream, playhead, archived)`.
Loading an aggregate only reads events that are not archived, so the index gets smaller and skips archived events.
Generate a new migration or run `event-sourcing:schema:update` to apply the change.

### jsonb on PostgreSQL

On PostgreSQL, the `StreamDoctrineDbalStore` and `TaggableDoctrineDbalStore` now create the
`event_payload` and `custom_headers` columns as `jsonb` instead of `json`.
Generate a new migration or run `event-sourcing:schema:update` to apply the change.

```sql
ALTER TABLE event_store ALTER event_payload TYPE JSONB;
ALTER TABLE event_store ALTER custom_headers TYPE JSONB;
```

:::warning
Changing the column type rewrites the whole table and locks it exclusively in the meantime.
Plan a maintenance window for big event stores.
:::

:::warning
`jsonb` does not keep the key order, whitespaces and duplicate keys of the stored json
and rejects strings containing the null byte (`\u0000`).
The migration fails if such a string is already stored in one of the columns.
:::

## Stream

The stream handling has been reworked. Previously the `Stream` was an interface that every store had to
implement on its own (`ArrayStream`, `StreamDoctrineDbalStoreStream`, `TaggableDoctrineDbalStoreStream`,
`GeneratorStream`, ...). Now there is a single generic implementation that you can reuse.

### Stream interface

The `Patchlevel\EventSourcing\Store\Stream` interface has been removed and replaced by the concrete final
class `Patchlevel\EventSourcing\Message\Stream`.

All stores now return a `Patchlevel\EventSourcing\Message\Stream` from their `load()` method.
The following store specific stream implementations have been removed:

* `Patchlevel\EventSourcing\Store\ArrayStream`
* `Patchlevel\EventSourcing\Store\StreamDoctrineDbalStoreStream`
* `Patchlevel\EventSourcing\Store\TaggableDoctrineDbalStoreStream`
* `Patchlevel\EventSourcing\Subscription\Engine\GeneratorStream`

The new `Stream` class implements `Iterator` and accepts any `iterable<Message>` in its constructor.
The `index()`, `position()`, `end()` and `close()` methods remain available.
In addition there are now the helper methods `toList()`, `toArray()`, `transform()` and `chunk()`.

The `Patchlevel\EventSourcing\Store\StreamClosed` exception has been moved to
`Patchlevel\EventSourcing\Message\StreamClosed`.

### Pipe

`Patchlevel\EventSourcing\Message\Pipe` has been removed. Use `Stream::transform()` instead.

before:

```php
use Patchlevel\EventSourcing\Message\Pipe;

$messages = (new Pipe($messages, $translator))->toArray();
```
after:

```php
use Patchlevel\EventSourcing\Message\Stream;

$messages = (new Stream($messages))->transform($translator)->toList();
```
## Message

### AggregateHeader

`Patchlevel\EventSourcing\Aggregate\AggregateHeader` has been removed
and replaced with the following headers:

* `Patchlevel\EventSourcing\Store\Header\StreamNameHeader`
* `Patchlevel\EventSourcing\Store\Header\PlayheadHeader`
* `Patchlevel\EventSourcing\Store\Header\RecordedOnHeader`

### Header registration

`Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistryFactory::create()` now expects a
`Patchlevel\EventSourcing\Metadata\ClassLocator` instead of a list of paths.
Only the located headers are registered, the library headers are no longer added implicitly.

Before:

```php
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;

$registry = (new AttributeMessageHeaderRegistryFactory())->create(['src/Header']);
```
After:

```php
use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Metadata\FilesystemClassLocator;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;

$registry = (new AttributeMessageHeaderRegistryFactory())->create(
    new FilesystemClassLocator(['src/Header'], Header::class),
);
```
`MessageHeaderRegistry::createWithInternalHeaders()` has been removed.
Use the `AttributeMessageHeaderRegistryFactory` with an `InMemoryClassLocator` instead.

Before:

```php
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistry;

$registry = MessageHeaderRegistry::createWithInternalHeaders(['application' => ApplicationHeader::class]);
```
After:

```php
use Patchlevel\EventSourcing\Metadata\InMemoryClassLocator;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;

$registry = (new AttributeMessageHeaderRegistryFactory())->create(
    new InMemoryClassLocator([ApplicationHeader::class]),
);
```
Every located class must have a `#[Header]` attribute, otherwise a `ClassIsNotAHeader` exception is thrown.
Header names must be unique. If two located classes use the same name, a `HeaderAlreadyInRegistry` exception is thrown.

`DefaultHeadersSerializer::createDefault()` no longer registers any header.
The stores keep their own headers in separate columns, so they don't need them.
If you serialize the store headers yourself, register them with the locator of the store:
`Patchlevel\EventSourcing\Store\Header\StreamStoreHeaderLocator` or
`Patchlevel\EventSourcing\Store\Header\TaggableStoreHeaderLocator`.

### StreamStartHeader

`Patchlevel\EventSourcing\Store\StreamStartHeader` has been moved to
`Patchlevel\EventSourcing\Repository\MessageDecorator\StreamStartHeader`.
The header name `newStreamStart` is unchanged, so stored messages stay readable.

If you use the split stream feature, you need to register the header in the headers serializer of your store
with the `SplitStreamHeaderLocator`.
Keep it registered as long as your store contains messages with this header.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Repository\MessageDecorator\SplitStreamHeaderLocator;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Store\StreamDoctrineDbalStore;

/**
 * @var Connection $connection
 * @var EventSerializer $eventSerializer
 */
$store = new StreamDoctrineDbalStore(
    $connection,
    $eventSerializer,
    DefaultHeadersSerializer::createFromLocator(new SplitStreamHeaderLocator()),
);
```

### AggregateToStreamHeaderTranslator

`Patchlevel\EventSourcing\Message\Translator\AggregateToStreamHeaderTranslator` has been removed.
It was only needed to migrate from the removed `DoctrineDbalStore` to the `StreamDoctrineDbalStore`,
so do this migration while you are still on 3.x.

### MessageDecorator

The message decorators are no longer bound to the repository.
The following classes have been moved, update your imports:

* `Patchlevel\EventSourcing\Repository\MessageDecorator\MessageDecorator` to `Patchlevel\EventSourcing\Message\Decorator\MessageDecorator`
* `Patchlevel\EventSourcing\Repository\MessageDecorator\ChainMessageDecorator` to `Patchlevel\EventSourcing\Message\Decorator\ChainMessageDecorator`
* `Patchlevel\EventSourcing\Repository\MessageDecorator\EventTagDecorator` to `Patchlevel\EventSourcing\Message\Decorator\EventTagDecorator`

The `SplitStreamDecorator` stays in `Patchlevel\EventSourcing\Repository\MessageDecorator`, only a repository splits a stream.

before:

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Repository\MessageDecorator\MessageDecorator;

final class OnSystemRecordedDecorator implements MessageDecorator
{
    public function __invoke(Message $message): Message
    {
        return $message->withHeader(new SystemHeader('system'));
    }
}
```
after:

```php
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;

final class OnSystemRecordedDecorator implements MessageDecorator
{
    public function __invoke(Message $message): Message
    {
        return $message->withHeader(new SystemHeader('system'));
    }
}
```
### Message decorators on all write paths

The `message_decorators` of the container are now also called for the events of a
[decision](dynamic-consistency-boundary.md) and for the events emitted by subscribers, not only for the events of aggregates.
There the message has no `PlayheadHeader` and no `RecordedOnHeader` yet.
If one of your decorators reads them, check with `Message::hasHeader()` first.

## Hydrator

`patchlevel/hydrator` has been updated to version 2.0.
It was rebuilt on top of a middleware stack and brings its own breaking changes,
for example the `MetadataHydrator` was replaced by the `StackHydrator`,
and custom normalizers now receive a `$context` array in `normalize` and `denormalize`.
Follow the [hydrator upgrade guide](https://github.com/patchlevel/hydrator/blob/2.0.x/UPGRADE-2.0.md) for these.

## Serializer

### Upcasting

The upcaster of this library has been removed in favor of the `UpcastExtension` of the hydrator.
This affects the following classes:

* `Patchlevel\EventSourcing\Serializer\Upcast\Upcast`
* `Patchlevel\EventSourcing\Serializer\Upcast\Upcaster`
* `Patchlevel\EventSourcing\Serializer\Upcast\UpcasterChain`

Implement `Patchlevel\Hydrator\Extension\Upcast\Upcaster` instead and register it on the hydrator.
The upcaster now gets the class metadata of the resolved event instead of the event name.

before:

```php
use Patchlevel\EventSourcing\Serializer\Upcast\Upcast;
use Patchlevel\EventSourcing\Serializer\Upcast\Upcaster;

final class ProfileCreatedEmailLowerCastUpcaster implements Upcaster
{
    public function __invoke(Upcast $upcast): Upcast
    {
        if ($upcast->eventName !== 'profile.created') {
            return $upcast;
        }

        return $upcast->replacePayloadByKey('email', strtolower($upcast->payload['email']));
    }
}
```
after:

```php
use Patchlevel\Hydrator\Extension\Upcast\Upcaster;
use Patchlevel\Hydrator\Metadata\ClassMetadata;

final class ProfileCreatedEmailLowerCastUpcaster implements Upcaster
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    public function upcast(ClassMetadata $metadata, array $data, array $context): array
    {
        if ($metadata->className !== ProfileCreated::class) {
            return $data;
        }

        $data['email'] = strtolower($data['email']);

        return $data;
    }
}
```
Upcasters can no longer rename events. Use the `aliases` option of the `#[Event]` attribute instead.

before:

```php
use Patchlevel\EventSourcing\Serializer\Upcast\Upcast;
use Patchlevel\EventSourcing\Serializer\Upcast\Upcaster;

final class EventNameRenameUpcaster implements Upcaster
{
    public function __invoke(Upcast $upcast): Upcast
    {
        if ($upcast->eventName === 'profile.created') {
            return $upcast->replaceEventName('profile.registered');
        }

        return $upcast;
    }
}
```
after:

```php
use Patchlevel\EventSourcing\Attribute\Event;

#[Event(name: 'profile.registered', aliases: ['profile.created'])]
final class ProfileRegistered
{
}
```
### DefaultEventSerializer

The `$upcaster` constructor argument of `DefaultEventSerializer` has been removed.
`DefaultEventSerializer::createFromPaths()` no longer accepts an upcaster and a cryptographer,
pass a configured hydrator instead.

before:

```php
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Serializer\Upcast\UpcasterChain;
use Patchlevel\Hydrator\Cryptography\PayloadCryptographer;

/** @var PayloadCryptographer $cryptographer */
$serializer = DefaultEventSerializer::createFromPaths(
    ['src/Domain'],
    new UpcasterChain([new ProfileCreatedEmailLowerCastUpcaster()]),
    $cryptographer,
);
```
after:

```php
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\Hydrator\CoreExtension;
use Patchlevel\Hydrator\Extension\Cryptography\BaseCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\CryptographyExtension;
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;
use Patchlevel\Hydrator\Extension\Upcast\UpcastExtension;
use Patchlevel\Hydrator\StackHydratorBuilder;

/** @var CipherKeyStore $cipherKeyStore */
$hydrator = (new StackHydratorBuilder())
    ->useExtension(new CoreExtension())
    ->useExtension(new UpcastExtension(beforeTransform: [new ProfileCreatedEmailLowerCastUpcaster()]))
    ->useExtension(new CryptographyExtension(BaseCryptographer::createWithOpenssl($cipherKeyStore)))
    ->build();

$serializer = DefaultEventSerializer::createFromPaths(['src/Domain'], $hydrator);
```
## Snapshot

### DefaultSnapshotStore

`DefaultSnapshotStore::createDefault()` no longer accepts a `PayloadCryptographer` as second argument,
pass a configured hydrator instead.

before:

```php
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\Hydrator\Cryptography\PayloadCryptographer;

/** @var PayloadCryptographer $cryptographer */
$snapshotStore = DefaultSnapshotStore::createDefault($adapters, $cryptographer);
```
after:

```php
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\Hydrator\Hydrator;

/** @var Hydrator $hydrator */
$snapshotStore = DefaultSnapshotStore::createDefault($adapters, $hydrator);
```
## Sensitive Data

The legacy cryptography of the hydrator (`PersonalDataPayloadCryptographer`, `#[PersonalData]`, ...)
has been removed. Use the `CryptographyExtension` of the hydrator instead,
see the [hydrator upgrade guide](https://github.com/patchlevel/hydrator/blob/2.0.x/UPGRADE-2.0.md#cryptography)
and the [sensitive data](sensitive-data.md) documentation.

:::danger
Data encrypted with the legacy `PersonalDataPayloadCryptographer` can no longer be decrypted.
The new cryptographer does not recognize the legacy format and passes the encrypted value through unchanged.
Migrate your store and snapshots to the new format while you are still on 3.x,
where the `CryptographyExtension` can read legacy data with the legacy cryptographer as fallback.
:::

### Attributes

The attributes have been moved to the cryptography extension and `PersonalData` has been renamed to `SensitiveData`:

* `Patchlevel\Hydrator\Attribute\DataSubjectId` is now `Patchlevel\Hydrator\Extension\Cryptography\Attribute\DataSubjectId`
* `Patchlevel\Hydrator\Attribute\PersonalData` is now `Patchlevel\Hydrator\Extension\Cryptography\Attribute\SensitiveData`

before:

```php
use Patchlevel\EventSourcing\Identifier\Uuid;
use Patchlevel\Hydrator\Attribute\DataSubjectId;
use Patchlevel\Hydrator\Attribute\PersonalData;

final class EmailChanged
{
    public function __construct(
        #[DataSubjectId]
        public readonly Uuid $profileId,
        #[PersonalData(fallback: 'unknown')]
        public readonly string $email,
    ) {
    }
}
```
after:

```php
use Patchlevel\EventSourcing\Identifier\Uuid;
use Patchlevel\Hydrator\Extension\Cryptography\Attribute\DataSubjectId;
use Patchlevel\Hydrator\Extension\Cryptography\Attribute\SensitiveData;

final class EmailChanged
{
    public function __construct(
        #[DataSubjectId]
        public readonly Uuid $profileId,
        #[SensitiveData(fallback: 'unknown')]
        public readonly string $email,
    ) {
    }
}
```

### DoctrineCipherKeyStore

The legacy `Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore`, which used the `crypto_keys` table,
has been removed.
`Patchlevel\EventSourcing\Cryptography\ExtensionDoctrineCipherKeyStore` has been renamed to
`Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore`. It still uses the `cryptography_keys` table.

before:

```php
use Patchlevel\EventSourcing\Cryptography\ExtensionDoctrineCipherKeyStore;

$cipherKeyStore = new ExtensionDoctrineCipherKeyStore($connection);
```
after:

```php
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;

$cipherKeyStore = new DoctrineCipherKeyStore($connection);
```
To delete the personal data of a subject, call `removeWithSubjectId()`.
`remove()` now expects the id of a single cipher key.

before:

```php
use Patchlevel\Hydrator\Cryptography\Store\CipherKeyStore;

/** @var CipherKeyStore $cipherKeyStore */
$cipherKeyStore->remove($profileId);
```
after:

```php
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;

/** @var CipherKeyStore $cipherKeyStore */
$cipherKeyStore->removeWithSubjectId($profileId);
```
## Schema

### DoctrineSchemaSubscriber

The `Patchlevel\EventSourcing\Schema\DoctrineSchemaSubscriber` has been removed.
use the `Patchlevel\EventSourcing\Schema\DoctrineSchemaListener` instead.
