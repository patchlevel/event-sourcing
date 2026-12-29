# Personal Data (GDPR)

According to GDPR, personal data must be able to be deleted upon request.
But here we have the problem that our events are immutable and we cannot easily manipulate the event store.

The first solution is not to save the personal data in the Event Store at all
and use something different for this, for example a separate table or an ORM.

The other option the library offers is crypto shredding.
In this process, the personal data is encrypted with a key that is assigned to a subject (like person).
When saving and reading the events, this key is then used to convert the data.
This key with the subject is saved in a database.

As soon as a request for data deletion comes,
you can simply delete the key and the personal data can no longer be decrypted.

## Configuration

Encrypting and decrypting is handled by the library.
You just have to configure the events accordingly.
And if you use snapshots, you have to configure your aggregates too.

### DataSubjectId

In order for the correct key to be used, a subject ID must be defined.
Without Subject Id, no personal data can be encrypted or decrypted.

```php
use Patchlevel\EventSourcing\Aggregate\Uuid;
use Patchlevel\Hydrator\Attribute\DataSubjectId;

final class EmailChanged
{
    public function __construct(
        #[DataSubjectId]
        public readonly Uuid $profileId,
        // ...
    ) {
    }
}
```
:::tip
You can use the `DataSubjectId` in aggregates for snapshots too.
:::

### PersonalData

Next, you have to mark the properties that should be encrypted with the `#[PersonalData]` attribute.

```php
use Patchlevel\EventSourcing\Aggregate\Uuid;
use Patchlevel\Hydrator\Attribute\DataSubjectId;
use Patchlevel\Hydrator\Attribute\PersonalData;

final class EmailChanged
{
    public function __construct(
        #[DataSubjectId]
        public readonly Uuid $profileId,
        #[PersonalData]
        public readonly string|null $email,
    ) {
    }
}
```
:::tip
You can use the `PersonalData` in aggregates for snapshots too.
:::

If the information could not be decrypted, then a fallback value will be used.
The default fallback value is `null`.
You can change this by setting the `fallback` parameter or using the `fallbackCallable` parameter.

```php
use Patchlevel\EventSourcing\Aggregate\Uuid;
use Patchlevel\Hydrator\Attribute\DataSubjectId;
use Patchlevel\Hydrator\Attribute\PersonalData;

final class ProfileChanged
{
    public function __construct(
        #[DataSubjectId]
        public readonly Uuid $profileId,
        #[PersonalData(fallback: 'unknown')]
        public readonly string $name,
        #[PersonalData(fallbackCallable: [self::class, 'createAnonymousEmail'])]
        public readonly string $email,
    ) {
    }

    public static function createAnonymousEmail(string $subjectId): string
    {
        return sprintf('%s@example.com', $subjectId);
    }
}
```
:::danger
You have to deal with this case in your business logic such as aggregates and subscriptions.
:::

:::note
The normalized data is encrypted. This means that this happens after the `extract` or before the `hydrate`.
:::

## Setup

In order for the system to work, a few things have to be done.

### Cipher Key Store

The keys must be stored somewhere. For this we provide a doctrine implementation.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;

/** @var Connection $dbalConnection */
$cipherKeyStore = new DoctrineCipherKeyStore($dbalConnection);
```
To use the `DoctrineCipherKeyStore` you need to register this service in Doctrine Schema Director.
Then the table will be added automatically.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;
use Patchlevel\EventSourcing\Schema\ChainDoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaDirector;
use Patchlevel\EventSourcing\Store\Store;

/**
 * @var Connection $dbalConnection
 * @var DoctrineCipherKeyStore $cipherKeyStore
 * @var Store $store
 */
$schemaDirector = new DoctrineSchemaDirector(
    $dbalConnection,
    new ChainDoctrineSchemaConfigurator([
        $store,
        $cipherKeyStore,
    ]),
);
```
### Personal Data Payload Cryptographer

Now we have to put the whole thing together in a Personal Data Payload Cryptographer.

```php
use Patchlevel\Hydrator\Cryptography\PersonalDataPayloadCryptographer;
use Patchlevel\Hydrator\Cryptography\Store\CipherKeyStore;

/** @var CipherKeyStore $cipherKeyStore */
$cryptographer = PersonalDataPayloadCryptographer::createWithDefaultSettings($cipherKeyStore);
```
:::tip
You can specify the cipher method with the second parameter.
:::

### Event Serializer Integration

The last step is to integrate the cryptographer into the event store.

```php
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\Hydrator\Cryptography\PersonalDataPayloadCryptographer;

/** @var PersonalDataPayloadCryptographer $cryptographer */
DefaultEventSerializer::createFromPaths(
    [__DIR__ . '/Events'],
    cryptographer: $cryptographer,
);
```
:::note
More information can be found in the [events](events.md) documentation.
:::

### Snapshot Store Integration

And for the snapshot store.

```php
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\Hydrator\Cryptography\PersonalDataPayloadCryptographer;

/** @var PersonalDataPayloadCryptographer $cryptographer */
$snapshotStore = DefaultSnapshotStore::createDefault(
    [
        /* adapters... */
    ],
    $cryptographer,
);
```
:::note
More information can be found in the [snapshots](snapshots.md) documentation.
:::

:::success
Now you can save and read events with personal data.
:::

## Remove personal data

To remove personal data, you can either remove the key manually or do it with a processor.

```php
use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\Hydrator\Cryptography\Store\CipherKeyStore;

#[Processor('delete_personal_data')]
final class DeletePersonalDataProcessor
{
    public function __construct(
        private readonly CipherKeyStore $cipherKeyStore,
    ) {
    }

    #[Subscribe(UserHasRequestedDeletion::class)]
    public function handleUserHasRequestedDeletion(Message $message): void
    {
        $event = $message->event();

        $this->cipherKeyStore->remove($event->personId);
    }
}
```
## Migrate to the cryptography extension

The `PersonalDataPayloadCryptographer` is removed with 4.0 and the data it encrypted cannot be read there anymore.
If you use it, you have to migrate your data to the `CryptographyExtension` of the hydrator while you are still on 3.x.

:::danger
Do not upgrade to 4.0 before you have finished all steps, otherwise the encrypted data is not readable.
Create a backup before you start and delete it as soon as you no longer need it,
because it contains the old data together with the old keys.
:::

### Read both formats

First, configure a hydrator that reads both formats and always writes the new one.
The new keys are stored by the `ExtensionDoctrineCipherKeyStore` in the table `cryptography_keys`.
Add it to the schema director next to the `DoctrineCipherKeyStore` and update your schema.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Cryptography\ExtensionDoctrineCipherKeyStore;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventRegistryFactory;
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\Hydrator\CoreExtension;
use Patchlevel\Hydrator\Cryptography\PersonalDataPayloadCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\BaseCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\CryptographyExtension;
use Patchlevel\Hydrator\StackHydratorBuilder;

/**
 * @var Connection $dbalConnection
 * @var PersonalDataPayloadCryptographer $legacyCryptographer your current cryptographer
 */
$newCipherKeyStore = new ExtensionDoctrineCipherKeyStore($dbalConnection);

$hydrator = (new StackHydratorBuilder())
    ->useExtension(new CoreExtension())
    ->useExtension(new CryptographyExtension(
        BaseCryptographer::createWithOpenssl($newCipherKeyStore),
        $legacyCryptographer,
        true, // use the old attributes for the new cryptographer too
    ))
    ->build();

$serializer = new DefaultEventSerializer(
    (new AttributeEventRegistryFactory())->create([__DIR__ . '/Events']),
    $hydrator,
);

$snapshotStore = new DefaultSnapshotStore(
    [
        /* adapters... */
    ],
    $hydrator,
);
```
Keep the attributes on your events and aggregates for now.
The old cryptographer only knows `#[PersonalData]`, without it the old data is not decrypted anymore.

Increase the [version](snapshots.md) of all snapshots with personal data in the same step,
then they are created again in the new format.

:::warning
The previous version of your application cannot read the new format.
Do not run both versions at the same time.
:::

### Remove keys from both stores

Until the migration is finished, a person can have keys in both key stores.
If you only remove one of them, the personal data may still be readable.

```php
use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;
use Patchlevel\EventSourcing\Cryptography\ExtensionDoctrineCipherKeyStore;

#[Processor('delete_personal_data')]
final class DeletePersonalDataProcessor
{
    public function __construct(
        private readonly DoctrineCipherKeyStore $oldCipherKeyStore,
        private readonly ExtensionDoctrineCipherKeyStore $newCipherKeyStore,
    ) {
    }

    #[Subscribe(UserHasRequestedDeletion::class)]
    public function handleUserHasRequestedDeletion(UserHasRequestedDeletion $event): void
    {
        $this->oldCipherKeyStore->remove($event->personId);
        $this->newCipherKeyStore->removeWithSubjectId($event->personId);
    }
}
```
### Migrate the events

Now copy all events into a new table with the [store migration command](cli.md#store-migration-command).
Both stores use the serializer from above, so the events are encrypted in the new format when they are saved.

```php
use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Console\Command\StoreMigrateCommand;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Store\StreamDoctrineDbalStore;

/**
 * @var Connection $dbalConnection
 * @var EventSerializer $serializer
 */
$oldStore = new StreamDoctrineDbalStore($dbalConnection, $serializer);

$newStore = new StreamDoctrineDbalStore(
    $dbalConnection,
    $serializer,
    config: [
        'table_name' => 'event_store_new',
        'keep_index' => true,
    ],
);

$command = new StoreMigrateCommand($oldStore, $newStore);
```
The `keep_index` option is important, otherwise the positions of your subscriptions no longer match the events.
Only use it for the migration, the store of your application must not have it enabled.

If you still use the `DoctrineDbalStore`, you can switch to the `StreamDoctrineDbalStore` in the same run.
Use it as the old store and pass the `AggregateToStreamHeaderTranslator` to the command.

:::warning
The command copies the events only once. Events that are saved in the meantime are missing in the new table,
so stop your application and your workers during the migration.
:::

:::note
If the key of a person was already removed, the fallback value is saved in the new store.
You can no longer change it with the `fallback` option afterwards.
:::

### Clean up

When your application uses the new table, you can remove everything that belongs to the old format:

* Replace the attributes of the namespace `Patchlevel\Hydrator\Attribute` in your events and aggregates:
  `DataSubjectId` with `Patchlevel\Hydrator\Extension\Cryptography\Attribute\DataSubjectId`
  and `PersonalData` with `Patchlevel\Hydrator\Extension\Cryptography\Attribute\SensitiveData`.
* Remove the second and third argument of the `CryptographyExtension`.
* Remove the old key store from the schema director and from the processor.
* Drop the old event table and the `crypto_keys` table.

## Learn more

* [How to use the hydrator](https://github.com/patchlevel/hydrator)
* [How to define aggregates](aggregate.md)
* [How to define events](events.md)
* [How to normalize data](normalizer.md)
