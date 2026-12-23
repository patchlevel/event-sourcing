# Message

A message is a construct that contains additional meta information for each event in the form of headers.
The messages are created in the repository as soon as an aggregate is saved.
These messages are then stored in the store and dispatched to the event bus.

Here is a simple example without headers:

```php
use Patchlevel\EventSourcing\Message\Message;

$message = Message::create(new NameChanged('foo'));
```
:::note
You don't have to create the message yourself, it is automatically created, saved and dispatched in
the [repository](repository.md).
:::

You can add a header using `withHeader`:

```php
use Patchlevel\EventSourcing\Clock\SystemClock;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\RecordedOnHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;

$clock = new SystemClock();
$message = Message::create(new NameChanged('foo'))
    ->withHeader(new StreamNameHeader('profile-bca7576c-536f-4428-b694-7b1f00c714b7'))
    ->withHeader(new PlayheadHeader(2))
    ->withHeader(new RecordedOnHeader($clock->now()));
```
:::note
The message object is immutable. It creates a new instance with the new data.
:::

You can also access the headers:

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;

/** @var Message $message */
$message->header(PlayheadHeader::class); // PlayheadHeader object
$message->hasHeader(PlayheadHeader::class); // true
$message->headers(); // [StreamNameHeader object, PlayheadHeader object, ...]
```
## Built-in headers

The library ships some headers which are set by the stores and the repository.

* `StreamNameHeader` - The name of the stream the message belongs to, in the format `[aggregateName]-[aggregateId]`.
* `PlayheadHeader` - The position of the message within its stream.
* `RecordedOnHeader` - The date and time when the message was recorded.
* `EventIdHeader` - The unique id of the event.
* `IndexHeader` - The global position of the message in the store.
* `TagsHeader` - The tags attached to the message (experimental).
* `ArchivedHeader` - Flag if the message is archived.
* `StreamStartHeader` - Flag if the message is the first message in a new stream, set by the [split stream](split-stream.md) feature.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\IndexHeader;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\RecordedOnHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;

/** @var Message $message */
$message->header(IndexHeader::class)->index; // 42
$message->header(StreamNameHeader::class)->streamName; // 'profile-e3e3e3e3-...'
$message->header(PlayheadHeader::class)->playhead; // 2
$message->header(RecordedOnHeader::class)->recordedOn; // DateTimeImmutable
$message->header(EventIdHeader::class)->eventId; // 'a4a4a4a4-4a4a-...'
```
:::warning
The `PlayheadHeader` is only added if the stream is playhead based.
Streams that are written without a playhead, for example [custom streams](store.md#custom-streams),
do not have this header. Use `hasHeader` before you access it.
:::

## Custom headers

You can also add custom headers to the message object. For example, you can add an application id.
To do this, you need to create a Header class.

```php
use Patchlevel\EventSourcing\Attribute\Header;

#[Header('application')]
class ApplicationHeader
{
    public function __construct(
        private readonly string $id,
    ) {
    }
}
```
Then you can add the header to the message object.

```php
use Patchlevel\EventSourcing\Message\Message;

$message = Message::create(new NameChanged('foo'))
    ->withHeader(new ApplicationHeader('app'));
```
:::warning
The header needs to be serializable. The library uses the hydrator to serialize and deserialize the headers.
So you can add normalize attributes to the properties if needed.
:::

:::note
You can read about how to pass additional headers to the message object in the [message decorator](message-decorator.md) docs.
:::

You can also access your custom headers:

```php
use Patchlevel\EventSourcing\Message\Message;

/** @var Message $message */
$message->header(ApplicationHeader::class);
```
### Alias

You can also define aliases for headers.
This can be useful when you want to rename a header but still need to read the messages with the old name.

```php
use Patchlevel\EventSourcing\Attribute\Header;

#[Header('app', aliases: ['application'])]
class ApplicationHeader
{
    public function __construct(
        private readonly string $id,
    ) {
    }
}
```
When saving, the name will always be used. However, when loading, aliases will also be taken into account.

:::note
An alias must not be used as a header name or as an alias of another header.
Otherwise a `HeaderAlreadyInRegistry` exception is thrown.
:::

### Register headers

The `DefaultHeadersSerializer` needs to know your header classes to resolve the header names.
The easiest way is to scan the directories where your headers are located.

```php
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;

$serializer = DefaultHeadersSerializer::createFromPaths(['src/Header']);
```
If you already know your header classes, or a library wants to provide its own headers,
you can pass a `ClassLocator` instead. The `InMemoryClassLocator` takes a list of classes,
the `ChainClassLocator` combines multiple locators.

```php
use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Metadata\ChainClassLocator;
use Patchlevel\EventSourcing\Metadata\FilesystemClassLocator;
use Patchlevel\EventSourcing\Metadata\InMemoryClassLocator;

$serializer = DefaultHeadersSerializer::createFromLocator(
    new ChainClassLocator([
        new FilesystemClassLocator(['src/Header'], Header::class),
        new InMemoryClassLocator([ApplicationHeader::class]),
    ]),
);
```
The header name is always taken from the `#[Header]` attribute.
Only the located headers are registered, nothing is added implicitly.

The stores keep their own headers like `StreamNameHeader` or `PlayheadHeader` in separate columns,
so you don't need to register them for the store. If you serialize these headers yourself,
you can use the locator of the store, e.g. `StreamStoreHeaderLocator` or `TaggableStoreHeaderLocator`.
Features which add headers to the messages provide their own locator,
like the `SplitStreamHeaderLocator` for the [split stream](split-stream.md) feature.

```php
use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Metadata\ChainClassLocator;
use Patchlevel\EventSourcing\Metadata\FilesystemClassLocator;
use Patchlevel\EventSourcing\Repository\MessageDecorator\SplitStreamHeaderLocator;
use Patchlevel\EventSourcing\Store\Header\StreamStoreHeaderLocator;

$serializer = DefaultHeadersSerializer::createFromLocator(
    new ChainClassLocator([
        new StreamStoreHeaderLocator(),
        new SplitStreamHeaderLocator(),
        new FilesystemClassLocator(['src/Header'], Header::class),
    ]),
);
```
:::warning
Header names must be unique. If two located classes use the same name,
a `HeaderAlreadyInRegistry` exception is thrown.
:::

## Missing headers

When a message is deserialized, every header name is resolved to its registered header class.
If a header name cannot be resolved, for example because the header class was removed or renamed,
the `DefaultHeadersSerializer` throws a `HeaderNameNotRegistered` exception by default.

In some cases you want to keep reading old messages that still contain such headers without losing
their data. For this you can configure which header names should be handled gracefully. Those headers
are collected into a single `MissingHeaders` object instead of crashing. The raw names and payloads are
preserved, so you could still access them.

```php
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;

$serializer = DefaultHeadersSerializer::createFromPaths(
    ['src/Header'],
    ['legacyApplication', 'legacyTenant'],
);
```
You can access the collected headers via the `MissingHeaders` object:

```php
use Patchlevel\EventSourcing\Message\MissingHeaders;

/** @var Message $message */
$missingHeaders = $message->header(MissingHeaders::class);
$missingHeaders->headers; // ['legacyApplication' => [...], 'legacyTenant' => [...]]
```
:::warning
Only the header names you list are handled gracefully. If a message contains an unregistered header
whose name is **not** in the list, deserialization still throws `HeaderNameNotRegistered`.
:::

If you want to handle every unregistered header gracefully, you can use the `*` wildcard:

```php
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;

$serializer = DefaultHeadersSerializer::createFromPaths(
    ['src/Header'],
    ['*'],
);
```
## Stream

A `Stream` wraps an iterable of messages and allows you to chain multiple translators with `transform`.
This can be used to manipulate, filter or expand messages or events.
This can be used for anti-corruption layers, data migration, or to fix errors in the event stream.

```php
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Message\Translator\ExcludeEventTranslator;
use Patchlevel\EventSourcing\Message\Translator\RecalculatePlayheadTranslator;

$stream = (new Stream($messages))->transform(
    new ExcludeEventTranslator([ProfileCreated::class]),
    new RecalculatePlayheadTranslator(),
);

foreach ($stream as $message) {
    // do something with the message
}
```
:::tip
A `Stream` is also what every store returns from its `load` method, so you can apply the same
transformations to the messages you read from the store. Besides iterating, a `Stream` offers
`toList()`, `toArray()` and `chunk()` to consume the messages.
:::

## Translator

Translator can be used to manipulate, filter or expand messages or events.
Translators can also be seen as middlewares.

### Exclude

With this translator you can exclude certain events.

```php
use Patchlevel\EventSourcing\Message\Translator\ExcludeEventTranslator;

$translator = new ExcludeEventTranslator([EmailChanged::class]);
```
### Include

With this translator you can only allow certain events.

```php
use Patchlevel\EventSourcing\Message\Translator\IncludeEventTranslator;

$translator = new IncludeEventTranslator([ProfileCreated::class]);
```
### Filter

If the translator `ExcludeEventTranslator` and `IncludeEventTranslator` are not sufficient,
you can also write your own filter.
This translator expects a callback that returns either true to allow events or false to not allow them.

```php
use Patchlevel\EventSourcing\Message\Translator\FilterEventTranslator;

$translator = new FilterEventTranslator(static function (object $event) {
    if (!$event instanceof ProfileCreated) {
        return true;
    }

    return $event->allowNewsletter();
});
```
### Exclude Events with Header

With this translator you can exclude events with a specific header.

```php
use Patchlevel\EventSourcing\Message\Translator\ExcludeEventWithHeaderTranslator;
use Patchlevel\EventSourcing\Store\ArchivedHeader;

$translator = new ExcludeEventWithHeaderTranslator(ArchivedHeader::class);
```
### Only Events with Header

With this translator you can only allow events with a specific header.

```php
use Patchlevel\EventSourcing\Message\Translator\IncludeEventWithHeaderTranslator;
use Patchlevel\EventSourcing\Store\ArchivedHeader;

$translator = new IncludeEventWithHeaderTranslator(ArchivedHeader::class);
```
### Replace

If you want to replace an event, you can use the `ReplaceEventTranslator`.
The first parameter you have to define is the event class that you want to replace.
And as a second parameter a callback, that the old event awaits and a new event returns.

```php
use Patchlevel\EventSourcing\Message\Translator\ReplaceEventTranslator;

$translator = new ReplaceEventTranslator(OldVisited::class, static function (OldVisited $oldVisited) {
    return new NewVisited($oldVisited->profileId());
});
```
### Until

A use case could also be that you want to look at the projection from a previous point in time.
You can use the `UntilEventTranslator` to only allow events that were `recorded` before this point in time.

```php
use Patchlevel\EventSourcing\Message\Translator\UntilEventTranslator;

$translator = new UntilEventTranslator(new DateTimeImmutable('2020-01-01 12:00:00'));
```
### Recalculate playhead

This translator can be used to recalculate the playhead.
The playhead must always be in ascending order so that the data is valid.
Some translators can break this order and the `RecalculatePlayheadTranslator` can fix this problem.

```php
use Patchlevel\EventSourcing\Message\Translator\RecalculatePlayheadTranslator;

$translator = new RecalculatePlayheadTranslator();
```
:::warning
The `RecalculatePlayheadTranslator` is stateful and needs to be.
You can't reuse the translator for multiple streams.
:::

:::tip
If you migrate your event stream, you can use the `RecalculatePlayheadTranslator` to fix the playhead.
:::

### Chain

If you want to group your translator, you can use one or more `ChainTranslator`.

```php
use Patchlevel\EventSourcing\Message\Translator\ChainTranslator;
use Patchlevel\EventSourcing\Message\Translator\ExcludeEventTranslator;
use Patchlevel\EventSourcing\Message\Translator\RecalculatePlayheadTranslator;

$translator = new ChainTranslator([
    new ExcludeEventTranslator([EmailChanged::class]),
    new RecalculatePlayheadTranslator(),
]);
```
### Custom Translator

You can also write a custom translator. The translator gets a message and can return `n` messages.
There are the following possibilities:

* Return only the message in an array to leave it unchanged.
* Put another message in the array to swap the message.
* Return an empty array to remove the message.
* Or return multiple messages to enrich the stream.

In our case, the domain has changed a bit.
In the beginning we had a `ProfileCreated` event that just created a profile.
Now we have a `ProfileRegistered` and a `ProfileActivated` event,
which should replace the `ProfileCreated` event.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Translator\Translator;

final class SplitProfileCreatedTranslator implements Translator
{
    public function __invoke(Message $message): array
    {
        $event = $message->event();

        if (!$event instanceof ProfileCreated) {
            return [$message];
        }

        $profileRegisteredMessage = Message::createWithHeaders(
            new ProfileRegistered($event->id(), $event->name()),
            $message->headers(),
        );

        $profileActivatedMessage = Message::createWithHeaders(
            new ProfileActivated($event->id()),
            $message->headers(),
        );

        return [$profileRegisteredMessage, $profileActivatedMessage];
    }
}
```
:::warning
Since we changed the number of messages, we have to recalculate the playhead.
:::

:::tip
You don't have to migrate the store directly for every change,
but you can also use the [upcasting](upcasting.md) feature.
:::

## Reducer

The `Reducer` is a construct that allows you to reduce messages to a state.
This can be used to build temporal projections or to create a read model.

### Initial state

The initial state is the state that is used at the beginning of the reduction.

```php
use Patchlevel\EventSourcing\Message\Reducer;

$state = (new Reducer())
    ->initState(['count' => 0])
    ->reduce($messages); // state is ['count' => 0]
```
### When

The `when` method is used to define a function that is called when a specific event occurs.
It gets the message and the current state and returns the new state.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Reducer;

$state = (new Reducer())
    ->initState([
        'names' => [],
    ])
    ->when(
        ProfileCreated::class,
        static function (Message $message, array $state): array {
            $state['names'][] = $message->event()->name;

            return $state;
        },
    )
    ->reduce($messages); // state is ['names' => ['foo', 'bar']]
```
### Match

You can also use the `match` method to define multiple events at once.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Reducer;

$state = (new Reducer())
    ->match([
        ProfileCreated::class => static function (Message $message, array $state): array {
            return [...$state, $message];
        },
    ])
    ->reduce($messages);
```
### Any

If you want to react to any event, you can use the `any` method.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Reducer;

$state = (new Reducer())
    ->any(
        static function (Message $message, array $state): array {
            return [...$state, $message];
        },
    )
    ->reduce($messages);
```
### Finalize

If you want to do something with the state after the reduction, you can use the `finalize` method.
This method gets the state and returns the new state.

```php
use Patchlevel\EventSourcing\Message\Reducer;

$state = (new Reducer())
    ->finalize(
        static function (array $state): array {
            return ['count' => count($state['messages'])];
        },
    )
    ->reduce($messages); // state is ['count' => 2]
```
## Learn more

* [How to decorate messages](message-decorator.md)
* [How to load aggregates](repository.md)
* [How to store messages](store.md)
* [How to use subscriptions](subscription.md)
* [How to use the event bus](event-bus.md)
