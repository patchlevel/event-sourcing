# Subscriptions

One core concept of event sourcing is the ability to react and process events in a different way.
This is where subscriptions and the subscription engine come into play.

There are different types of subscriptions. In most cases, we are talking about projectors and processors.
But you can use it for anything like migration, report or something else.

For this, we use the event store to get the events and process them.
The event store remains untouched and everything can always be reproduced from the events.

The subscription engine manages individual subscribers and keeps the subscriptions running.
Internally, the subscription engine does this by tracking where each subscriber is in the event stream.

## Subscriber

If you want to react to events, you have to create a subscriber.
Each subscriber needs a unique ID and a run mode.

```php
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('do_stuff', RunMode::Once)]
final class DoStuffSubscriber
{
}
```
:::note
For each subscriber ID, the engine will create a subscription.
If the subscriber ID changes, a new subscription will be created.
In some cases like projections, you want to change the subscriber ID to rebuild the projection.
:::

:::tip
You can use specific attributes for specific subscribers like `Projector` or `Processor`.
So you don't have to define the group and run mode every time.
:::

### Projector

You can create projections and read models with a subscriber.
We named this type of subscriber `projector`. But in the end it's the same.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('profile_1', RunMode::FromBeginning)]
final class ProfileProjector
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }
}
```
Mostly you want to process the events from the beginning.
For this reason, it is also possible to use the `Projector` attribute.
It extends the `Subscriber` attribute with a default group and run mode.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Projector;

#[Projector('profile_1')]
final class ProfileProjector
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }
}
```
:::warning
MySQL and MariaDB don't support transactions for DDL statements.
So you must use a different database connection for your subscriptions.
:::

:::tip
Add a version as suffix to the subscriber id
so you can increment it when the subscription changes.
Like `profile_1` to `profile_2`.
:::

### Processor

The other way to react to events is to take actions like sending an email, dispatch commands or change other aggregates.
We named this type of subscriber `processor`.

```php
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('welcome_email', RunMode::FromNow)]
final class WelcomeEmailProcessor
{
    public function __construct(
        private readonly Mailer $mailer,
    ) {
    }
}
```
Mostly you want to process the events from now,
because you don't want to email users who already have an account for a long time.

For this reason, it is also possible to use the `Processor` attribute.
It extends the `Subscriber` attribute with a default group and run mode.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Processor;

#[Processor('welcome_email')]
final class WelcomeEmailProcessor
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }
}
```
### Subscribe

A subscriber (projector/processor) can subscribe any number of events.
In order to say which method is responsible for which event, you need the `Subscribe` attribute.
There you can pass the event class to which the reaction should then take place.
The method itself must expect a `Message`, which then contains the event.
The method name itself doesn't matter.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('do_stuff', RunMode::Once)]
final class DoStuffSubscriber
{
    #[Subscribe(ProfileCreated::class)]
    public function onProfileCreated(Message $message): void
    {
        $profileCreated = $message->event();

        // do something
    }
}
```
:::tip
If you are using psalm then you can install the event sourcing [plugin](https://github.com/patchlevel/event-sourcing-psalm-plugin)
to make the event method return the correct type.
:::

### Subscribe all events

If you want to subscribe on all events, you can pass `*` or `Subscribe::ALL` instead of the event class.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Message\Message;

#[Subscriber('welcome_email', RunMode::FromNow)]
final class WelcomeSubscriber
{
    #[Subscribe('*')]
    public function onProfileCreated(Message $message): void
    {
        echo 'Welcome!';
    }
}
```
#### Argument Resolver

The library analyses the method signature and tries to resolve the arguments.
The order of the arguments doesn't matter, you can use multiple arguments and mix them.

##### Message Resolver

The message resolver resolves the `Message` object.
It looks for a parameter with the type `Message`.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('do_stuff', RunMode::Once)]
final class DoStuffSubscriber
{
    #[Subscribe(ProfileCreated::class)]
    public function onProfileCreated(Message $message): void
    {
        // do something
    }
}
```
##### Event Resolver

The event resolver resolves the event object.
It looks for a parameter with the type of the event.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('do_stuff', RunMode::Once)]
final class DoStuffSubscriber
{
    #[Subscribe(ProfileCreated::class)]
    public function onProfileCreated(ProfileCreated $profileCreated): void
    {
        // do something
    }
}
```
:::tip
You can also subscribe to multiple events and specify your argument using union type.
:::

##### Lookup Resolver

Sometimes you need to query previous events to build a projection.
For this you can use the `Lookup` service.
This service only has access to the messages before the current message.
Here is an example how you can use it in a projector.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Message\Reducer;
use Patchlevel\EventSourcing\Subscription\Lookup\Lookup;

#[Projector('public_profile')]
final class PublicProfileProjection
{
    // ... constructor

    #[Subscribe(Published::class)]
    public function onPublished(Lookup $lookup): void
    {
        $messages = $lookup
            ->currentStream()
            ->events(
                ProfileCreated::class,
                ProfileNameChanged::class,
            )->fetchAll();

        $state = (new Reducer())
            ->initState([
                'id' => null,
                'name' => null,
            ])
            ->match([
                ProfileCreated::class => static function (Message $message): array {
                    return [
                        'id' => $message->event()->id->toString(),
                        'name' => $message->event()->name,
                    ];
                },
                ProfileNameChanged::class => static function (Message $message, array $prevState): array {
                    return array_merge($prevState, [
                        'name' => $message->event()->name,
                    ]);
                },
            ])
            ->reduce($messages);

        $this->connection->insert('public_profile', $state);
    }

    // ... setup, teardown, ...
}
```
:::note
More information can be found in the [reducer](message.md#reducer) documentation.
:::

The lookup resolver is not registered by default. Pass a `LookupResolver` to the subscription engine
via the `argumentResolvers` argument; it needs the event store to read the previous messages from:

```php
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\LookupResolver;

$engine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberAccessorRepository,
    argumentResolvers: [
        new LookupResolver($store),
    ],
);
```
##### Recorded On Resolver

The recorded on resolver resolves the recorded on date.
It looks for a parameter with the type `DateTimeImmutable`.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('do_stuff', RunMode::Once)]
final class DoStuffSubscriber
{
    #[Subscribe(ProfileCreated::class)]
    public function onProfileCreated(DateTimeImmutable $recordedOn): void
    {
        // do something
    }
}
```
##### Partition Key Resolver

The partition key resolver resolves the key of the [partition](#partitioning) that processes the message.
It looks for a parameter with the `#[PartitionKey]` attribute, without partitions the value is `null`.

```php
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\PartitionKey;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Subscribe;

#[Projector('profile_1')]
#[Partition(new TenantPartitioner())]
final class ProfileProjector
{
    #[Subscribe(ProfileCreated::class)]
    public function onProfileCreated(ProfileCreated $event, #[PartitionKey]
    string $tenant,): void
    {
        // write into the database of the tenant
    }
}
```
##### Event Emitter Resolver

A subscriber can not only build a projection or trigger a side effect, it can also emit new events
back into the store. This is useful when one subscription should kick off another one: for example a
projection that, after it has been updated, wants a notification subscription to send a mail.

If you type-hint an `EventEmitter` argument in a subscribe method, it is injected automatically.
By default the emitted events are written into a dedicated stream named `subscription_<subscription-id>`.
The [partitions](#partitioning) of a subscriber share the stream of their subscriber.

```php
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Subscriber\EventEmitter\EventEmitter;

#[Subscriber('order_projection', RunMode::FromBeginning)]
final class OrderProjection
{
    #[Subscribe(OrderPlaced::class)]
    public function onOrderPlaced(OrderPlaced $event, EventEmitter $eventEmitter): void
    {
        // update the projection ...

        $eventEmitter->emit([new NotificationRequired($event->orderId)]);
    }
}
```
The `emit` method writes the events into the subscriber's own `subscription_<subscription-id>` stream.
If you want to target a different stream, use `linkTo`:

```php
$eventEmitter->linkTo('notifications', [new NotificationRequired($event->orderId)]);
```
:::info
The emitted events must be registered like any other event so the store can (de)serialize them.
:::

To configure the resolver, pass an `EventEmitterResolver` to the subscription engine via the
`argumentResolvers` argument; it needs the event store to append to. To also clean up the
subscription stream when a subscription is removed, register the `RemoveSubscriptionStreamListener`
on an event dispatcher and pass that to the engine as well:

```php
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnSubscriptionRemoved;
use Patchlevel\EventSourcing\Subscription\Engine\Listener\RemoveSubscriptionStreamListener;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\EventEmitterResolver;
use Symfony\Component\EventDispatcher\EventDispatcher;

$eventDispatcher = new EventDispatcher();
$eventDispatcher->addListener(
    OnSubscriptionRemoved::class,
    new RemoveSubscriptionStreamListener($store),
);

$engine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberAccessorRepository,
    eventDispatcher: $eventDispatcher,
    argumentResolvers: [
        new EventEmitterResolver($store),
    ],
);
```
###### When are events emitted

Emitting events while a subscription is *booting* would create duplicates on every replay, so by
default events are only emitted during `run` and the emitter is a noop during `boot`. You can change
this per subscriber with two attributes:

```php
use Patchlevel\EventSourcing\Attribute\EnableEventEmittingDuringBoot;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('order_projection', RunMode::FromBeginning)]
#[EnableEventEmittingDuringBoot]
final class OrderProjection
{
    // ...
}
```
* `EnableEventEmittingDuringBoot` — events are also emitted during `boot`.
* `DisableEventEmitting` — events are never emitted, not even during `run`.

:::info
When a subscription is removed, its `subscription_<subscription-id>` stream is removed from the store as
well (as long as the `RemoveSubscriptionStreamListener` is registered).
:::

##### Custom Resolvers

You can provide your own argument resolvers by implementing the `ArgumentResolver` interface.
This can be useful for providing direct access to custom headers or other data.
The `resolve` method receives an `ArgumentResolverContext` that gives you access to the current
`message`, the `subscription` and the `subscriber` metadata.

```php
use Patchlevel\EventSourcing\Metadata\Subscriber\ArgumentMetadata;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolverContext;

final class CustomResolver implements ArgumentResolver
{
    public function resolve(ArgumentMetadata $argument, ArgumentResolverContext $context): mixed
    {
        return $context->message->header(CustomHeader::class);
    }

    public function support(ArgumentMetadata $argument, string $eventClass): bool
    {
        return $argument->type->isIdentifiedBy(CustomHeader::class);
    }
}
```
### Setup

Subscribers can have one `setup` method that is executed when the subscription is created.
For this there is the attribute `Setup`. The method name itself doesn't matter.
This is especially helpful for projectors, as they can create the necessary structures for the projection here.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Setup;

#[Projector(self::TABLE)]
final class ProfileProjector
{
    private const TABLE = 'profile_v1';

    private Connection $connection;

    #[Setup]
    public function create(): void
    {
        $this->connection->executeStatement(
            sprintf('CREATE TABLE IF NOT EXISTS %s (id VARCHAR PRIMARY KEY, name VARCHAR NOT NULL);', self::TABLE),
        );
    }
}
```
:::danger
MySQL and MariaDB don't support transactions for DDL statements.
So you must use a different database connection in your projectors,
otherwise you will get an error when the subscription tries to create the table.
:::

:::warning
If you change the subscriber id, you must also change the table/collection name.
The subscription engine will create a new subscription with the new subscriber id.
That means the setup method will be called again and the table/collection will conflict with the old existing projection.
:::

:::note
Most databases have a limit on the length of the table/collection name.
The limit is usually 64 characters.
:::

### Teardown

Subscribers can have one `teardown` method that is executed when the subscription is removed.
For this there is the attribute `Teardown`.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Teardown;

#[Projector(self::TABLE)]
final class ProfileProjector
{
    private const TABLE = 'profile_v1';

    private Connection $connection;

    #[Teardown]
    public function drop(): void
    {
        $this->connection->executeStatement(sprintf('DROP TABLE IF EXISTS %s;', self::TABLE));
    }
}
```
:::danger
MySQL and MariaDB don't support transactions for DDL statements.
So you must use a different database connection in your projectors,
otherwise you will get an error when the subscription tries to create the table.
:::

:::warning
A teardown can only be performed for a subscription if the code for the subscriber with that subscriber ID still exists.
Another option is to use the `Cleanup` method.
:::

:::note
You can not mix the `cleanup` method with the `teardown` method.
:::

### Cleanup

Alternatively, you can use a `cleanup` method for cleanup tasks.
Unlike Teardown, this method is called when the subscription is created.
The tasks are then saved in the Subscription Store.
When removing the subscription, the subscriber is not necessary anymore,
as the cleanup can be performed using the tasks in the store and an associated external handler.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\Cleanup;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropIndexTask;

#[Projector(self::TABLE)]
final class ProfileProjector
{
    private const TABLE = 'profile_v1';

    private Connection $connection;

    #[Cleanup]
    public function drop(): array
    {
        return [new DropIndexTask(self::TABLE)];
    }
}
```
:::note
You can not mix the `cleanup` method with the `teardown` method.
:::

#### Dbal Cleanup Tasks

By default, we provide the following cleanup tasks for `doctrine/dbal`:

| Task            | Description                  |
|-----------------|------------------------------|
| `DropIndexTask` | Drops an index from a table. |
| `DropTableTask` | Drops a table.               |

:::note
If you are passing connection registry, you can use the connection name as parameter.
The `connectionName` parameter is optional and defaults to the default connection.
:::

:::tip
You can create your own cleanup tasks and handler.
For more information, see [Cleanup Handler](#cleanup-handler).
:::

### On Failed

The subscription engine has a [retry strategy](#retry-strategy) to retry subscriptions that have an error.
If this does not work, the subscription changes the status to failed and will be ignored in all future runs.
You can react to this transition and prevent it, so the subscription can skip the message and continue with the next one.
To do this, you can add a method with the `OnFailed` attribute.
If the method throws an exception, the subscription will be set to failed,
otherwise the subscription will continue with the next message.

```php
use Patchlevel\EventSourcing\Attribute\OnFailed;
use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Message\Message;

#[Processor('invoice')]
final class InvoiceProcessor
{
    #[Subscribe(OrderPlaced::class)]
    public function onOrderPlaced(OrderPlaced $orderPlaced): void
    {
        // an error occurs
    }

    #[OnFailed]
    public function onFailed(Message $message, Throwable $throwable): void
    {
        // do something (failed queue, logging, etc.), so the subscription can continue
    }
}
```
:::warning
Currently, the `OnFailed` method is only available for non-batchable subscribers.
:::

:::note
The `OnFailed` method is called after the retry strategy has decided that the subscription should be set to failed.
:::

### Versioning

As soon as the structure of a projection changes, or you need other events from the past,
you can change the subscriber ID to rebuild the projection.
This will trigger the subscription engine to create a new subscription and boot the projection from the beginning.

```php
use Patchlevel\EventSourcing\Attribute\Projector;

#[Projector('profile_2')]
final class ProfileSubscriber
{
   // ...
}
```
:::warning
If you change the `subscriberID`, you must also change the table/collection name.
Otherwise the table/collection will conflict with the old subscription.
:::

:::tip
Add a version as suffix to the subscriber id
so you can increment it when the subscription changes.
Like `profile_1` to `profile_2`.
:::

### Grouping

You can also group subscribers together and filter them in the subscription engine.
This is useful if you want to run subscribers in different processes or on different servers.

```php
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('profile_1', runMode: RunMode::Once, group: 'a')]
final class ProfileSubscriber
{
   // ...
}
```
:::note
The different attributes have different default groups.

* `Subscriber` - `default`
* `Projector` - `projector`
* `Processor` - `processor`

:::

### Run Mode

The run mode determines how the subscriber should behave.
There are three different modes:

#### From Beginning

The subscriber will start from the beginning of the event stream and process all events.
This is useful for subscribers that need to build up a projection from scratch.

```php
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('welcome_email', RunMode::FromBeginning)]
final class WelcomeEmailSubscriber
{
   // ...
}
```
:::tip
If you want to create projections and run from the beginning, you can use the `Projector` attribute.
:::

#### From Now

Certain subscribers operate exclusively on post-release events, disregarding historical data.
This is useful for subscribers that are only interested in events that occur after a certain point in time.
As example, a welcome email subscriber that only wants to send emails to new users.

```php
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('welcome_email', RunMode::FromNow)]
final class WelcomeEmailSubscriber
{
   // ...
}
```
:::tip
If you want to process events from now, you can use the `Processor` attribute.
:::

#### Once

This mode is useful for subscribers that only need to run once.
This is useful for subscribers to create reports or to migrate data.

```php
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\RunMode;

#[Subscriber('migration', RunMode::Once)]
final class MigrationSubscriber
{
   // ...
}
```
### Select Retry Strategy

You can select a retry strategy for your subscriber.
We preconfigured two strategies for you: `default` and `no_retry`.

* `default` - The default strategy retries the subscription 5 times.
* `no_retry` - The no retry strategy does not retry the subscription.

```php
use Patchlevel\EventSourcing\Attribute\RetryStrategy;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Message\Message;

#[Subscriber('welcome_email', RunMode::FromNow)]
#[RetryStrategy('default')]
final class WelcomeSubscriber
{
    #[Subscribe('*')]
    public function onProfileCreated(Message $message): void
    {
        echo 'Welcome!';
    }
}
```
You can configure or add more strategies if you want.
For more information, see the [retry strategy](#retry-strategy) documentation.

### Batching

You can also optimize the performance of your subscribers by processing a number of events in a batch.
This is particularly useful when projections need to be rebuilt.
To achieve this, you mark the relevant methods with the batch attributes.
The subscriber itself stays stateless: the `#[BatchBegin]` method returns a state object that the
engine keeps for you and hands back to the handler (via a `#[BatchState]` parameter) and to the
flush and rollback methods.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Attribute\BatchBegin;
use Patchlevel\EventSourcing\Attribute\BatchFlush;
use Patchlevel\EventSourcing\Attribute\BatchRollback;
use Patchlevel\EventSourcing\Attribute\BatchShouldFlush;
use Patchlevel\EventSourcing\Attribute\BatchState;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Subscribe;

final class MigrationBatch
{
    /** @var array<string, string> */
    public array $nameChanged = [];
}

#[Projector('profile_1')]
final class MigrationSubscriber
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    #[BatchBegin]
    public function beginBatch(): MigrationBatch
    {
        $this->connection->beginTransaction();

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
        foreach ($batch->nameChanged as $userId => $name) {
            $this->connection->executeStatement(
                'UPDATE user SET name = :name WHERE id = :id',
                ['name' => $name, 'id' => $userId],
            );
        }

        $this->connection->commit();
    }

    #[BatchShouldFlush]
    public function shouldFlush(MigrationBatch $batch): bool
    {
        return count($batch->nameChanged) > 1000;
    }

    #[BatchRollback]
    public function rollback(MigrationBatch $batch): void
    {
        $this->connection->rollBack();
    }
}
```
The `#[BatchBegin]` method is optional and called as soon as a subscriber wants to process an event.
If no suitable event is found in the stream, batching will not start, and this method will not be called.
Here, you can make all necessary preparations, such as opening a transaction, and optionally return the
state object that holds the data you collect during the batch.
If you do not define a `#[BatchBegin]` method, or it returns nothing, an empty `stdClass` object is used as the state.

The `#[BatchFlush]` method is called when batching was previously started, and one of the following conditions is met:
Either the Subscription Engine reaches its limit, or the stream is finished.
You can also pass `afterMessages` to the attribute (`#[BatchFlush(afterMessages: 1000)]`) to flush automatically
after that many messages, or implement a `#[BatchShouldFlush]` method for custom logic.
At this step, you must process all the data.

The `#[BatchRollback]` method is optional and called when an error occurs and the batching needs to be aborted.
Here, you can respond to the error and potentially perform a database rollback.

The `#[BatchShouldFlush]` method is optional and called after each handled event,
and you can decide whether the flush process should start now.
This helps to determine the batch size and thus avoid memory overflow.

:::danger
Make sure to fully process the data in the `#[BatchFlush]` method and close any open transactions.
Otherwise, it may lead to inconsistent data.
:::

:::note
The position of the subscriber is only updated after a successful flush.
In case of an error, the position remains at the state before the batch started.
:::

:::tip
Use `#[BatchFlush(afterMessages: ...)]` or a `#[BatchShouldFlush]` method to prevent memory leaks.
This allows you to decide when it's suitable to process the data and then release the memory.
:::

### Partitioning

A subscriber is normally a single subscription: one worker processes it at a time, and an error stops it completely.
With `#[Partition]` the subscriber is split into one subscription per partition key.
The partitions are processed independently, so several workers can process them in parallel,
and an error only stops the partition it happened in.

The `#[Partition]` attribute on the subscriber class takes a partitioner, which returns the partition key of a message.
Choose a key from your domain that groups everything that has to be processed in order, like the tenant or the aggregate.
The `StreamPartitioner` creates one partition per stream, e.g. per aggregate.

```php
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Subscription\Partitioner\StreamPartitioner;

#[Projector('profile_1')]
#[Partition(new StreamPartitioner())]
final class ProfileProjector
{
    #[Subscribe(ProfileCreated::class)]
    public function onProfileCreated(ProfileCreated $event): void
    {
        // ...
    }
}
```
#### Built-in partitioners

* `StreamPartitioner`: one partition per stream, e.g. per aggregate.
* `TagPartitioner`: the tag with a prefix is the key, e.g. `new TagPartitioner('course')` for the `course:{id}` tags
  of `#[EventTag(prefix: 'course')]`. A message needs exactly one tag with the prefix.
* `BucketPartitioner`: spreads the keys of another partitioner over a fixed number of partitions,
  e.g. `new BucketPartitioner(new StreamPartitioner(), 16)`. Everything with the same key stays in the same bucket.
* `HashedPartitioner`: hashes the key of another partitioner, so it is always short and any characters are fine.

```php
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Subscription\Partitioner\BucketPartitioner;
use Patchlevel\EventSourcing\Subscription\Partitioner\StreamPartitioner;

#[Projector('profile_1')]
#[Partition(new BucketPartitioner(new StreamPartitioner(), 16))]
final class ProfileProjector
{
    // ...
}
```
:::tip
With one partition per aggregate the number of partitions grows with the aggregates.
Use the `BucketPartitioner` for a fixed number, or remove idle partitions, see below.
:::

#### Custom partitioner

For another key, implement the `Partitioner` interface.
The partitioner is created by the attribute, so it can only get constant values, e.g. the name of a header.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Subscription\Partitioner\Partitioner;

final class TenantPartitioner implements Partitioner
{
    public function __invoke(Message $message): string
    {
        return $message->header(TenantHeader::class)->tenant;
    }
}
```
```php
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\Projector;

#[Projector('profile_1')]
#[Partition(new TenantPartitioner())]
final class ProfileProjector
{
    // ...
}
```
#### How partitions work

The subscription with the subscriber id is the main subscription. It never calls your subscribe methods.
Instead, it resolves the partition key of every message exactly once and puts the message into the inbox of that partition.
Partitions are created on the fly as new keys appear, get the id `{subscriber id}#{partition key}`
and start with the group, run mode and status of the main subscription.
A partition only processes the messages in its inbox and is only claimed by a worker if its inbox has messages.
The built-in message loaders load exactly these messages. A custom message loader can do the same by implementing
`IndexMessageLoader`, otherwise a partition reads the range of its inbox and skips the other messages.

Setup, teardown and cleanup belong to the subscriber as a whole and only run on the main subscription.
Removing the main subscription removes its partitions as well.
If the main subscription is in error, the whole subscriber waits until it is retried.

:::warning
The order of messages is only guaranteed within a partition, never across partitions.
Give all events of an aggregate the same key if your projection relies on their order.
:::

:::note
The partition key must be a non-empty string and the partition id must not exceed 255 bytes.
A subscriber id must not contain `#`, it is reserved for the ids of the partitions.
:::

:::tip
Changing the partitioner is safe: messages that were already routed stay in their partition.
Only the order between the old and the new partition of the same aggregate is not guaranteed during the change.
:::

:::note
A partition stays booting until it processed the messages routed while booting, new messages it processes until then
do not emit events. Use `#[EnableEventEmittingDuringBoot]` or the run mode `FromNow` if they have to.
:::

:::note
With [batching](#batching), every partition has its own batch and the partitions are processed one after another.
Many small partitions therefore mean many small batches.
:::

:::note
Commands like pause, reactivate, remove or refresh load all partitions of a subscriber at once.
With very many keys, keep the number of partitions bounded with the `BucketPartitioner` or `removeIdleAfter`.
:::

#### Removing idle partitions

By default a partition is kept forever, also after it processed its inbox.
With many keys, like one per aggregate, set `removeIdleAfter` to the seconds after which an idle partition is removed.
A partition is idle when it is active, its inbox is empty and it was not saved for that long.
The next message of its key creates it again, so nothing is lost.

```php
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Subscription\Partitioner\StreamPartitioner;

#[Projector('profile_1')]
#[Partition(new StreamPartitioner(), removeIdleAfter: 3600)]
final class ProfileProjector
{
    // ...
}
```
The main subscription removes the idle partitions of its subscriber in its run, at most 1000 at a time.
Partitions in error or paused ones are kept.

#### Circuit breaker

A failure that hits every partition, like a database that is down, would put every partition into the error status
and let each of them use up its retries. To prevent that, the engine counts the failing partitions of a subscriber.
If a number of them fail in a row, without any success in between, the failure counts as systemic:
the main subscription goes into the error status, the partitions that failed are set back,
and no other partition is processed until the main subscription is retried.
After that, the partitions continue where they were, without having used up any retries.

The default is 5 failures in a row, you can change it on the attribute.

```php
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Subscription\Partitioner\StreamPartitioner;

#[Projector('profile_1')]
#[Partition(new StreamPartitioner(), maxConsecutiveFailures: 20)]
final class ProfileProjector
{
    // ...
}
```
:::note
A partition without retries left only fails and calls its `#[OnFailed]` method at the end of the run,
if the circuit breaker did not trip.
:::

## Subscription Engine

The subscription engine manages individual subscribers and keeps the subscriptions running.
Internally, the subscription engine does this by tracking where each subscriber is in the event stream
and keeping all subscriptions up to date.

It also takes care that new subscribers are booted and old ones are removed again.
If something breaks, the subscription engine marks the individual subscriptions as faulty and retries them.

Each subscription is processed independently: the engine claims one subscription at a time with a
row lock, reads its own substream from its own position, processes it and
commits in a short transaction before moving on to the next one. This has two consequences:

* An error in one subscription no aborts the whole run, the other subscriptions keep going.
* Multiple workers can run the engine in parallel and share the work automatically (see
  [Parallel processing](#parallel-processing)).

:::tip
The Subscription Engine was inspired by the following two blog posts:

* [Projection Building Blocks: What you'll need to build projections](https://barryosull.com/blog/projection-building-blocks-what-you-ll-need-to-build-projections/)
* [Managing projectors is harder than you think](https://barryosull.com/blog/managing-projectors-is-harder-than-you-think/)

:::

## Subscription ID

The subscription ID is taken from the associated subscriber and corresponds to the subscriber ID.
Unlike the subscriber ID, the subscription ID can no longer change.
If the Subscriber ID is changed, a new subscription will be created with this new subscriber ID.
So there are two subscriptions, one with the old subscriber ID and one with the new subscriber ID.

## Subscription Position

Furthermore, the position in the event stream is stored for each subscription.
So that the subscription engine knows where the subscription stopped and must continue.

## Subscription Status

There is a lifecycle for each subscription.
This cycle is tracked by the subscription engine.

```mermaid
stateDiagram-v2
    direction LR
    [*] --> New
    New --> Booting
    New --> Active
    New --> Error
    Booting --> Active
    Booting --> Paused
    Booting --> Finished
    Booting --> Error
    Active --> Paused
    Active --> Finished
    Active --> Detached
    Active --> Error
    Paused --> Booting
    Paused --> Active
    Paused --> Detached
    Finished --> Active
    Finished --> Detached
    Error --> New
    Error --> Booting
    Error --> Active
    Error --> Paused
    Error --> Failed
    Failed --> New
    Failed --> Booting
    Failed --> Active
    Failed --> [*]
    Detached --> Active
    Detached --> [*]
```
### New

A subscription is created and "new" if a subscriber exists with an ID that is not yet tracked.
This can happen when either a new subscriber has been added, the subscriber ID has changed
or the subscription has been manually deleted from the subscription store.
You can then set up the subscription so that it is booting or active.
In this step, the subscription engine also tries to call the `setup` method if available.

### Booting

Booting status is reached when the setup process is finished.
In this step the subscription engine tries to catch up to the current event stream.
When the process is finished, the subscription is set to active or finished.

### Active

The active status describes the subscriptions currently being actively managed by the subscription engine.
These subscriptions have a subscriber, follow the event stream and should be up-to-date.

### Paused

A subscription can manually be paused. It will then no longer be updated by the subscription engine.
This can be useful if you want to pause a subscription for a certain period of time.
You can also reactivate the subscription if you want so that it continues.

### Finished

A subscription is finished if the subscriber has the mode `RunMode::Once`.
This means that the subscription is only run once and then set to finished if it reaches the end of the event stream.
You can also reactivate the subscription if you want so that it continues.

### Detached

If an active or finished subscription exists in the subscription store
that does not have a subscriber in the source code with a corresponding subscriber ID,
then this subscription is marked as detached.
This happens when either the subscriber has been deleted
or the subscriber ID of a subscriber has changed.
In the last case there should be a new subscription with the new subscriber ID.

A detached subscription does not automatically become active again when the subscriber exists again.
This happens, for example, when an old version was deployed again during a rollback.

There are two options to reactivate the subscription:

* Reactivate the subscription, so that the subscription is active again.
* Remove the subscription and rebuild it from scratch.

### Error

If an error occurs in a subscriber, then the subscription is set to Error.
This can happen in the create process, in the boot process or in the run process.
This subscription will then no longer boot/run until the subscription is reactivated or retried.

The subscription engine has a retry strategy to retry subscriptions that have an error.
It tries to reactivate the subscription after a certain time and a certain number of attempts.
If this does not work, the subscription changes the status to failed.

### Failed

If the retry strategy says that the subscription should not be retried anymore,
e.g. the maximum number of retry attempts has been reached, then the subscription is set to failed.
The subscription will be now ignored by the subscription engine in all future runs.

There are two options here:

* Reactivate the subscription, so that the subscription is in the previous state again.
* Remove the subscription and rebuild it from scratch.

## Setup

In order for the subscription engine to be able to do its work, you have to assemble it beforehand.

### Message Loader

The subscription engine needs a message loader to load the messages.
We provide two implementations by default.
Which one has a better performance depends on the use case.

:::tip
We recommend the `GapResolverStoreMessageLoader` as it handles gaps in the stream.
:::

#### Store Message Loader

The store message loader loads all the messages from the event store.

```php
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\StoreMessageLoader;

/** @var Store $store */
$messageLoader = new StoreMessageLoader($store);
```
#### Event Filtered Store Message Loader

The event filtered store message loader loads only the messages that are relevant for the subscribers.
It looks before loading the messages which subscribers are interested in the events.
Then it loads with a filter only the relevant messages.

```php
use Patchlevel\EventSourcing\Metadata\Event\EventMetadataFactory;
use Patchlevel\EventSourcing\Subscription\Engine\EventFilteredStoreMessageLoader;

/**
 * @var Store $store
 * @var EventMetadataFactory $eventMetadataFactory
 * @var SubscriberAccessorRepository $subscriberRepository
 */
$messageLoader = new EventFilteredStoreMessageLoader(
    $store,
    $eventMetadataFactory,
    $subscriberRepository,
);
```
#### Gap Resolver Store Message Loader

Relational databases can lead to so-called gaps in the stream.
There's a [blog post](https://event-driven.io/en/ordering_in_postgres_outbox/) by Oskar Dudycz
that describes the problem very well.

By default, we use a write lock for our event store
to ensure that only one process can write at the same time to maintain order and completeness.
However, there is still a small chance that the gap will occur.
To detect and prevent these, we've introduced the `GapResolverStoreMessageLoader`.

```php
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use Psr\Clock\ClockInterface;

/**
 * @var Store $store
 * @var ClockInterface $clock
 */
$messageLoader = new GapResolverStoreMessageLoader(
    $store,
    $clock,
    [0, 5, 50, 500], // default: retries in milliseconds (0 means immediate)
    new DateInterval('PT5M'), // default: detection window when to retry (5 minutes)
);
```
### Subscription Store

The Subscription Engine uses a subscription store to store the status of each subscription.
We provide a Doctrine implementation of this by default.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;

/** @var Connection $connection */
$subscriptionStore = new DoctrineSubscriptionStore($connection);
```
So that the schema for the subscription store can also be created,
we have to tell the `DoctrineSchemaDirector` our schema configuration.
Using `ChainDoctrineSchemaConfigurator` we can add multiple schema configurators.
In our case they need the `DoctrineSchemaDirector` from the event store and subscription store.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Schema\ChainDoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaDirector;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;

/**
 * @var Connection $connection
 * @var Store $eventStore
 * @var DoctrineSubscriptionStore $subscriptionStore
 */
$schemaDirector = new DoctrineSchemaDirector(
    $connection,
    new ChainDoctrineSchemaConfigurator([
        $eventStore,
        $subscriptionStore,
    ]),
);
```
:::note
You can find more about the schema configurator in the [store](store.md) documentation.
:::

### Retry Strategy

The subscription engine uses a retry strategy to retry subscriptions that have an error.
If the retry strategy says that the subscription should not be retried anymore,
e.g. the maximum number of retry attempts has been reached, then the subscription is set to failed.

#### Clock Based Retry Strategy

We provide a clock based retry strategy by default.
You can configure the base delay, the delay factor and the maximum number of attempts.

* `baseDelay` - The base delay in seconds.
* `delayFactor` - The factor by which the delay is multiplied after each attempt.
* `maxAttempts` - The maximum number of attempts.

```php
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;

$retryStrategy = new ClockBasedRetryStrategy(
    baseDelay: 5,
    delayFactor: 2,
    maxAttempts: 5,
);
```
#### Non Retry Strategy

If you don't want to retry subscriptions that have an error, you can use the non retry strategy.
The subscription will be set to failed after the first error.

```php
use Patchlevel\EventSourcing\Subscription\RetryStrategy\NoRetryStrategy;

$retryStrategy = new NoRetryStrategy();
```
#### Custom Retry Strategy

You can write your own strategy by implementing the `RetryStrategy` interface.
The `shouldRetry` method is asked on every run whether the errored subscription should be picked up again.

```php
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategy;
use Patchlevel\EventSourcing\Subscription\Subscription;

final class AlwaysRetryStrategy implements RetryStrategy
{
    public function shouldRetry(Subscription $subscription): bool
    {
        return true;
    }
}
```
A plain `RetryStrategy` can never mark a subscription as failed.
The subscription stays in the error status and is offered to `shouldRetry` again on every run.
To give up at some point, implement `ConditionalRetryStrategy` instead.
It adds a `canRetry` method that answers whether a retry is possible at all.
As soon as `canRetry` returns `false`, the subscription is set to failed and is skipped in all future runs.

```php
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ConditionalRetryStrategy;
use Patchlevel\EventSourcing\Subscription\Subscription;

final class TenAttemptsRetryStrategy implements ConditionalRetryStrategy
{
    public function canRetry(Subscription $subscription): bool
    {
        return $subscription->retryAttempt() < 10;
    }

    public function shouldRetry(Subscription $subscription): bool
    {
        return $this->canRetry($subscription);
    }
}
```
:::note
Both built-in strategies implement `ConditionalRetryStrategy`.
The `ClockBasedRetryStrategy` returns `false` in `canRetry` once `maxAttempts` is reached,
the `NoRetryStrategy` always returns `false`.
:::

:::warning
`shouldRetry` is called on every run of the subscription engine, so keep it cheap.
Use `canRetry` for the "is there any point in trying again" decision and `shouldRetry`
for the "is it time to try again" decision.
:::

#### Retry Strategy Repository

You can define multiple retry strategies and select them by name in the subscriber.
This is useful if you have different retry strategies for different subscribers.
Here is an example how you can configure the repository.

```php
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\NoRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;

$retryStrategyRepository = new RetryStrategyRepository([
    'default' => new ClockBasedRetryStrategy(
        baseDelay: 5,
        delayFactor: 2,
        maxAttempts: 5,
    ),
    'no_retry' => new NoRetryStrategy(),
]);
```
:::note
This is what our default configuration looks like if you do not define the retry strategy.
:::

:::tip
You can change the default retry strategy by defining the name in the constructor as second parameter.
:::

### Cleanup Handler

You can also create your own cleanup tasks with associated handlers.
First, create a task class that has all necessary information for the task.
In our example, we create a task that deletes a collection from MongoDB.

```php
final class DropCollection
{
    public function __construct(
        public readonly string $collectionName,
    ) {
    }
}
```
:::warning
The task class must be serializable. It will be stored in the subscription store.
:::

The next step is to create a handler for the task.
The handler must implement the `CleanupHandler` interface.

```php
use MongoDb\Database;
use Patchlevel\EventSourcing\Subscription\Cleanup\CleanupTaskHandler;

final class MongodbCleanupTaskHandler implements CleanupTaskHandler
{
    public function __construct(
        private readonly Database $database,
    ) {
    }

    public function __invoke(object $task): void
    {
        if (!($task instanceof DropCollection)) {
            return;
        }

        $this->database->dropCollection($task->collectionName);
    }

    public function supports(object $task): bool
    {
        return $task instanceof DropCollection;
    }
}
```
Lastly, we have to add the new handler to `DefaultCleaner`,
which is responsible for cleaning up subscriptions.

```php
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;

$cleaner = new DefaultCleaner([
    new MongodbCleanupTaskHandler($mongodbDatabase),
]);
```
:::warning
You need to pass the Cleaner to the Subscription Engine.
:::

#### Dbal Cleanup Task Handler

We provide a Dbal cleanup task handler by default.
More information about the available tasks can be found in the [Dbal Cleanup Tasks](#dbal-cleanup-tasks) documentation.

```php
use Doctrine\Dbal\Connection;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DbalCleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;

/** @var Connection $connection */
$cleaner = new DefaultCleaner([
    new DbalCleanupTaskHandler($connection),
]);
```
If you have multiple database connections and want to use the `DbalCleanupTaskHandler` to clean up the respective databases,
you can also pass a `ConnectionRegistry` (from `doctrine/persistence`) to the `DbalCleanupTaskHandler`.
Then you can pass the connection name as parameter in the cleanup task and the handler will use the corresponding connection to execute the task.

```php
use Doctrine\Persistence\ConnectionRegistry;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DbalCleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;

/** @var ConnectionRegistry $connectionRegistry */
$cleaner = new DefaultCleaner([
    new DbalCleanupTaskHandler($connectionRegistry),
]);
```
### Subscriber Accessor

The subscriber accessor repository is responsible for providing the subscribers to the subscription engine.
We provide a metadata subscriber accessor repository by default.

```php
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;

/**
 * @var object $subscriber1
 * @var object $subscriber2
 * @var object $subscriber3
 */
$subscriberAccessorRepository = new MetadataSubscriberAccessorRepository([
    $subscriber1,
    $subscriber2,
    $subscriber3,
]);
```
### Subscription Engine

Now we can create the subscription engine and plug together the necessary services.
The message loader is needed to load the messages, the Subscription Store to store the subscription state
and we need the subscriber accessor repository. Optionally, we can also pass a retry strategy.
If we want to use the cleanup feature, we need to pass the cleanup handlers.
Finally, we can pass an event dispatcher to hook into the engine with own listeners.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DbalCleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @var MessageLoader $messageLoader
 * @var DoctrineSubscriptionStore $subscriptionStore
 * @var MetadataSubscriberAccessorRepository $subscriberAccessorRepository
 * @var RetryStrategyRepository $retryStrategyRepository
 * @var LoggerInterface $logger
 * @var Connection $projectionConnection
 */
$subscriptionEngine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberAccessorRepository,
    $retryStrategyRepository, // optional, if not set the default retry strategy is used
    $logger, // optional
    new DefaultCleaner([new DbalCleanupTaskHandler($projectionConnection)]), // optional but required if you want to use the cleanup feature
    new EventDispatcher(), // optional, to hook into the engine with own listeners
    [], // optional, own argument resolvers
    [], // optional, subscriber middlewares
);
```
### Engine Events

The `DefaultSubscriptionEngine` dispatches events during processing on the passed event dispatcher.
You can register your own listeners to hook into the engine, for example for logging, metrics or batching.

| Event                    | Description                                                          |
|--------------------------|----------------------------------------------------------------------|
| `OnCommand`              | A command was passed to the engine for execution                     |
| `OnSubscriptions`        | The engine determined the subscriptions for the current command      |
| `OnBeforeHandleMessage`  | Before `OnHandleMessage`, a listener can stop the subscription here  |
| `OnHandleMessage`        | A message is about to be passed to a subscriber                      |
| `OnHandleMessageSuccess` | A message was successfully handled by a subscriber                   |
| `OnHandleMessageError`   | An error occurred while a subscriber was handling a message          |
| `OnSubscriptionProcessed`| A subscription finished its stream (ended or limit reached)          |
| `OnResult`               | The engine finished the command and returns the result               |

Every `OnHandleMessage` is followed by exactly one `OnHandleMessageSuccess` or `OnHandleMessageError`.
With `OnBeforeHandleMessage::$stop` a listener stops the subscription for the rest of the run,
the message and the following ones are processed in a later run and `OnHandleMessage` is not dispatched.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnHandleMessageError;
use Symfony\Component\EventDispatcher\EventDispatcher;

$eventDispatcher = new EventDispatcher();
$eventDispatcher->addListener(
    OnHandleMessageError::class,
    static function (OnHandleMessageError $event): void {
        // own error handling like logging or metrics
    },
);
```
### Subscriber Middleware

A subscriber middleware wraps the call of a subscriber for one message:
the call of its subscribe method and the call of its [on failed](#on-failed) method.
Unlike the engine events, a middleware runs around the subscriber, so it can open something before the call
and is guaranteed to close it afterwards, even if the subscriber fails.
This is useful for a logging context, a tenant switch or tracing.

```php
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;
use Psr\Log\LoggerInterface;

final class LoggingMiddleware implements SubscriberMiddleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(SubscriberCall $call, Closure $next): void
    {
        $context = [
            'subscription' => $call->subscription->id(),
            'type' => $call->type->value,
        ];

        $this->logger->info('start', $context);

        try {
            $next();
        } finally {
            $this->logger->info('end', $context);
        }
    }
}
```
The `SubscriberCall` gives you the `message`, the `subscription` and the `metadata` of the subscriber.
Its `type` tells you which method is called:

| Type                            | Description                                                                              |
|---------------------------------|------------------------------------------------------------------------------------------|
| `SubscriberCallType::Subscribe` | The subscribe method is called with the message                                          |
| `SubscriberCallType::Failed`    | The on failed method is called, `throwable` holds the error the subscription failed with |

The middlewares are passed to the `DefaultSubscriptionEngine`. The first one is the outermost.

```php
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Psr\Log\LoggerInterface;

/**
 * @var MessageLoader $messageLoader
 * @var SubscriptionStore $subscriptionStore
 * @var MetadataSubscriberAccessorRepository $subscriberAccessorRepository
 * @var LoggerInterface $logger
 */
$subscriptionEngine = new DefaultSubscriptionEngine(
    $messageLoader,
    $subscriptionStore,
    $subscriberAccessorRepository,
    subscriberMiddlewares: [new LoggingMiddleware($logger)],
);
```
:::note
The arguments of the subscribe method are resolved inside the middlewares,
so an [event emitter](#event-emitter-resolver) is used within their scope.
:::

:::warning
A middleware is only called if the subscriber is called.
It is not called if the subscriber has no subscribe method for the event,
if a listener stopped the subscription with `OnBeforeHandleMessage::$stop`
or if the message is only routed into the inbox of a [partition](#partitioning).
The methods of a subscriber that get no message are not wrapped either:
setup, teardown, cleanup and the methods of a [batch](#batching).
:::

:::tip
If a middleware does not call `$next`, the subscriber is skipped and the message counts as processed.
An exception thrown by a middleware is handled like an exception of the subscriber.
This also applies to the on failed method: if it is skipped the subscription moves on,
if the middleware throws the subscription fails.
:::

### Catch up Subscription Engine

If aggregates are used in the processors and new events are generated there,
then they are not part of the current subscription engine run and will only be processed during the next run or boot.
This is usually not a problem in dev or prod environment because a worker is used
and these events will be processed at some point. But in testing it is not so easy.
For this reason, we have the `CatchUpSubscriptionEngine` decorator.

```php
use Patchlevel\EventSourcing\Subscription\Engine\CatchUpSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$catchupSubscriptionEngine = new CatchUpSubscriptionEngine($subscriptionEngine);
```
:::tip
You can use the `CatchUpSubscriptionEngine` in your tests to process the events immediately.
:::

### Throw on error Subscription Engine

This is another decorator for the subscription engine. It throws an exception if a subscription is in error state.
This is useful for testing or development to get directly feedback if something is wrong.

```php
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\ThrowOnErrorSubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$throwOnErrorSubscriptionEngine = new ThrowOnErrorSubscriptionEngine($subscriptionEngine);
```
:::warning
This is only for testing or development. Don't use it in production.
The subscription engine has a built-in retry strategy to retry subscriptions that have failed.
:::

### Run Subscription Engine after save

You can trigger the subscription engine after calling the `save` method on the repository.
This means that a worker to run the subscriptions is not needed.

```php
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Repository\RunSubscriptionEngineRepositoryManager;

/**
 * @var SubscriptionEngine $subscriptionEngine
 * @var RepositoryManager $defaultRepositoryManager
 */
$eventBus = new RunSubscriptionEngineRepositoryManager(
    $defaultRepositoryManager,
    $subscriptionEngine,
    ['id1', 'id2'], // filter subscribers by id
    ['group1', 'group2'], // filter subscribers by group
    100, // limit the number of messages
);
```
:::danger
By using this, you can't wrap the repository in a transaction.
A rollback is not supported and can break the subscription engine.
Internally, the events are saved in a transaction to ensure data consistency.
:::

:::note
More about the repository manager can be found in the [repository](repository.md) documentation.
:::

:::tip
You can perfectly use it in development or testing.
Especially in combination with the `CatchUpSubscriptionEngine` and `ThrowOnErrorSubscriptionEngine` decorators.
:::

## Usage

The Subscription Engine is controlled with command objects.
Each command is passed to the `execute` method, which returns a `Result` with the errors that occurred.
Every command accepts `ids` and `groups` parameters to filter the subscriptions the command should be applied to.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(
    new Run(
        ids: ['profile_1', 'welcome_email'],
        groups: ['default'],
    ),
);
```
:::note
An `OR` check is made for the respective criteria and all criteria are checked with an `AND`.
:::

### Setup

New subscriptions need to be set up before they can be used.
In this step, the subscription engine also tries to call the `setup` method if available.
After the setup process, the subscription is set to booting or active.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Setup());
```
:::tip
You can skip the booting step with the `skipBooting` parameter: `new Setup(skipBooting: true)`.
:::

### Boot

You can boot the subscriptions with the `Boot` command.
All booting subscriptions will catch up to the current event stream.
After the boot process, the subscription is set to active or finished.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Boot());
```
:::tip
You can limit the number of processed messages with the `limit` parameter: `new Boot(limit: 100)`.
The limit applies **per subscription**, so one call processes at most `limit` messages for each
booting subscription.
:::

### Run

All active subscriptions are continued and updated here.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Run());
```
:::tip
You can limit the number of processed messages with the `limit` parameter: `new Run(limit: 100)`.
The limit applies **per subscription**: one `Run` call processes at most `limit` messages for each
active subscription, so up to `limit × number of subscriptions` messages in total. It also defines
the checkpoint and lock-hold granularity, a unit of at most `limit` messages commits atomically and
the lock is released afterwards.
:::

### Parallel processing

Because every subscription is claimed independently by a worker,
you can start the same command in several worker processes at once.
Each worker takes the next available subscription while avoiding subscriptions that are already being processed,
so the workload is distributed across workers without any static configuration.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

// run this in as many worker processes as you like, they balance themselves
/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Run(limit: 100));
```
The per-subscription order is always preserved. There is no global ordering across different
subscriptions, but since subscriptions are independent of each other this does not matter.
To process a single subscriber in parallel, split it into [partitions](#partitioning).

### Processing several subscriptions together

By default every subscription is claimed and processed in its own transaction.
With `subscriptionsPerClaim`, several subscriptions are processed together: the stream is read once from the lowest
position, and the group is committed in one transaction.
Only subscriptions whose positions are at most `limit` apart (1000 without a limit) form a group,
so a subscription that is rebuilt does not hold back the ones that are up to date.
Partitions are claimed in groups of 100 by default, because they only read their inbox and are often many.
The `limit` of a group of subscriptions applies to the whole group, the one of a group of partitions to every
single partition, so such a group processes up to `partitionsPerClaim × limit` messages in one transaction.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Run(limit: 100, subscriptionsPerClaim: 10, partitionsPerClaim: 200));
```
An error still only stops the subscription it happened in, the others of the group are committed.
Partitions and other subscriptions are never mixed in one group.
Subscribers with [batching](#batching) are processed one after another within a group, so their batches never overlap.

:::warning
A group holds the locks of all its subscriptions until it is committed.
Large groups make the work spread worse over several workers.
:::

:::note
This requires a database that supports `SKIP LOCKED` (PostgreSQL and MySQL do). SQLite serializes
writes anyway and simply ignores the clause, so a single worker is used there.
:::

### Teardown

If subscriptions are detached, they can be cleaned up here.
The subscription engine also tries to call the `teardown` method if available.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Teardown;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Teardown());
```
### Remove

You can also directly remove a subscription regardless of its status.
An attempt is made to call the `teardown` method if available.
But the entry will still be removed if it doesn't work.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Remove;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Remove());
```
### Reactivate

If a subscription had an error or is outdated, you can reactivate it.
As a result, the subscription gets in the last status again.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Reactivate;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Reactivate());
```
### Pause

Pausing a subscription is also possible.
The subscription will then no longer be managed by the subscription engine.
You can reactivate the subscription if you want so that it continues.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Pause;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Pause());
```
### Refresh

If you change the metadata of a subscriber in the code (e.g. `runMode`, `group` or `cleanupTasks`),
you can use the `Refresh` command to update the existing subscriptions in the store.

```php
use Patchlevel\EventSourcing\Subscription\Engine\Command\Refresh;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptionEngine->execute(new Refresh());
```
### Status

To get the current status of all subscriptions, you can get them using the `subscriptions` method.
A `SubscriptionEngineCriteria` can be passed to filter the subscriptions.

```php
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngineCriteria;

/** @var SubscriptionEngine $subscriptionEngine */
$subscriptions = $subscriptionEngine->subscriptions(new SubscriptionEngineCriteria());

foreach ($subscriptions as $subscription) {
    echo $subscription->status()->value;
}
```
The ids of the criteria match the subscription id or the subscriber id,
so a partitioned subscriber includes all its partitions.

To count the subscriptions per status without loading them, use the `stats` method.

```php
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngineCriteria;
use Patchlevel\EventSourcing\Subscription\Status;

/** @var SubscriptionEngine $subscriptionEngine */
$stats = $subscriptionEngine->stats(new SubscriptionEngineCriteria(['profile_1'], partitions: true));

echo $stats->total();
echo $stats->count(Status::Error);
```
If the store supports partitions, `inbox` holds how many messages wait in the inboxes of the matching partitions
and in how many partitions, otherwise it is `null`.

```php
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngineCriteria;

/** @var SubscriptionEngine $subscriptionEngine */
$stats = $subscriptionEngine->stats(new SubscriptionEngineCriteria(['profile_1'], partitions: true));

echo $stats->inbox?->messages;
echo $stats->inbox?->partitions;
```
## Learn more

* [How to use CLI commands](cli.md)
* [How to create Messages](message.md)
* [How to Test](testing.md)
