# Causation

When a guest checks in, a processor sends a welcome mail and another one books the minibar, and each of them records
new events. Weeks later you want to know why a certain event exists.
The causation answers that: every recorded event knows the flow it belongs to and what caused it.
It is stored in the headers of the event, so it also works if a [subscriber](subscription.md) processes the event
hours later in another process.

:::note
The causation is enabled by default in the [container](container.md). Without the container you have to
[set it up](#setup) yourself.
:::

## Terms

| Term | Meaning |
|------|---------|
| correlation id | The id of a flow: everything that follows from one trigger, like a request or a console command. |
| causation | The direct cause of a message: a command, an event that was processed, or the trigger itself. |
| cause | What causes the messages that are created right now. It only exists at runtime. |

## Headers

Every event that is recorded while a cause is open gets two headers.
The `CorrelationHeader` holds the id of the flow, the `CausationHeader` holds the cause.

Commands are not persisted. So the causation of an event does not only name the command,
it holds the whole chain up to the first cause that can be found again:
an event in the store or the trigger of the flow.

```php
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\Message;

/** @var Message $message */
$correlationId = $message->header(CorrelationHeader::class)->id;
$causation = $message->header(CausationHeader::class);

$causation->id; // the id of the command
$causation->type; // CauseType::Command
$causation->name; // the class of the command
$causation->parent?->id; // the id of the event that was processed
$causation->parent?->type; // CauseType::Event
$causation->parent?->handler; // the id of the subscriber that dispatched the command
```
An example: a guest checks in with a command. A processor reacts to the event and sends a welcome mail with another command.
The headers of the events look like this:

| Event | Correlation | Causation |
|-------|-------------|-----------|
| `GuestIsCheckedIn` | id of `CheckIn` | command `CheckIn` |
| `WelcomeMailSent` | id of `CheckIn` | command `SendWelcomeMail`, parent: event `GuestIsCheckedIn` handled by `welcome_mail` |

The different types of causes:

| Type | Id | Name | Handler |
|------|----|------|---------|
| `CauseType::Command` | generated for each dispatch | class of the command | - |
| `CauseType::Event` | id of the event | - | who processed the event, e.g. the id of the subscriber |
| `CauseType::External` | correlation id of the flow | what you pass, e.g. the name of a route | - |

:::note
An event that is recorded without a cause gets no headers. If it is processed later, it is the root of its own flow
and its event id is the correlation id.
:::

:::warning
The header names `correlation` and `causation` are reserved. A message that is saved directly with the
[store](store.md), without a repository, a decision or an event emitter, gets no headers.
:::

## Causes

The library opens a cause at these places:

| Place | Cause |
|-------|-------|
| [Command bus](command-bus.md) dispatches a command | The command. Its parent is the cause that is open at that moment. |
| [Subscription engine](subscription.md) calls a subscriber with an event | The event with the id of the subscriber as handler. |
| The `DefaultEventBus` calls its listeners with an event | The event with the handler `event_bus`. A PSR-14 or a custom [event bus](event-bus.md) opens no cause. |

The cause of an event is built from the stored headers of the event only.
So you get the same result whether a subscriber runs in the request that recorded the event or in a worker later.

:::note
Setup, teardown and batch methods of a subscriber get no message, so there is no cause while they run.
:::

### Root cause

The trigger of a flow is not known to the library. Without it, the first command is the root of the flow
and its id is the correlation id. If you want to group everything that happens in a request,
open a root cause for it with the `CausationContext`.

```php
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Identifier\Uuid;

/**
 * @var CausationContext $causationContext
 * @var CommandBus $commandBus
 */
$causationContext->run(
    Cause::external(Uuid::generate()->toString(), 'POST /hotels/check-in'),
    static function () use ($commandBus): void {
        $commandBus->dispatch(new CheckIn('Hotel California', 'David'));
    },
);
```
If the lifecycle can not be wrapped in a callback, like a request in a framework, you can enter the cause
and close its scope later. Scopes have to be closed in the reverse order.

```php
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Identifier\Uuid;

/** @var CausationContext $causationContext */
$scope = $causationContext->enter(Cause::external(Uuid::generate()->toString(), 'POST /hotels/check-in'));

// handle the request

$scope->close();
```
:::warning
Do not open a root cause for a long-running worker, otherwise everything it ever does belongs to one flow.
In a long-running process you should call `$causationContext->reset()` between two requests or jobs as a safety net.
:::

:::danger
The name of a cause is stored in every event of the flow. Use the name of a route or of a command,
never a url or anything else that can contain personal data.
:::

## Setup

All parts have to share the same `CausationContext`.

```php
use Patchlevel\EventSourcing\Causation\CausationCommandBus;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\CausationMiddleware;
use Patchlevel\EventSourcing\Causation\CausationPropagator;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Message\Decorator\ContextDecorator;

$causationContext = new CausationContext();

// adds the headers to the events
$messageDecorator = new ContextDecorator(new CausationPropagator($causationContext));

// opens a cause for every event a subscriber processes
$subscriberMiddleware = new CausationMiddleware($causationContext);

/** @var CommandBus $commandBus */
$commandBus = new CausationCommandBus($commandBus, $causationContext);
```
The `ContextDecorator` is a [message decorator](message-decorator.md), pass it to the repository manager,
the `StoreEventAppender` and the `EventEmitterResolver`.
The `CausationMiddleware` is a [subscriber middleware](subscription.md#subscriber-middleware) of the subscription engine.

:::warning
The `CausationCommandBus` has to be the outermost command bus.
Only then a command that is [retried](command-bus.md#instant-retry) keeps its id.
:::

If you use the [event bus](event-bus.md), decorate its consumer as well.

```php
use Patchlevel\EventSourcing\Causation\CausationConsumer;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\EventBus\DefaultConsumer;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;

/**
 * @var CausationContext $causationContext
 * @var iterable<object> $listeners
 */
$eventBus = new DefaultEventBus(
    new CausationConsumer(DefaultConsumer::create($listeners), $causationContext),
);
```
:::tip
The `ContextDecorator` gives every event its id before it is stored.
So the listeners of the event bus can read the `EventIdHeader` too.
:::

With the [container](container.md) you only need the configuration, and you can turn the causation off there.

```php
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Container\Factory;

$container = Factory::create([
    'connection' => ['url' => 'pdo-pgsql://user:secret@localhost/app'],
    'causation' => true, // default, false turns it off
]);

$causationContext = $container->get(CausationContext::class);
```
## Propagation

If you send a message into a queue, the flow ends there, because the cause only lives in the current process.
With the `ContextPropagator` you can take the current context with you as a list of headers
and enter it again on the other side.

```php
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;

/**
 * @var ContextPropagator $contextPropagator
 * @var HeadersSerializer $headersSerializer
 */
$context = $headersSerializer->serialize($contextPropagator->inject());

// send $context with your job into the queue
```
On the receiving side you enter the context before you handle the job.

```php
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;

/**
 * @var ContextPropagator $contextPropagator
 * @var HeadersSerializer $headersSerializer
 * @var string $context
 */
$scope = $contextPropagator->extract($headersSerializer->deserialize($context));

try {
    // handle the job
} finally {
    $scope->close();
}
```
:::note
The container provides the `ContextPropagator` as a service.
Events in the store need no propagation, they carry the headers themselves.
:::

### Custom context

The propagator is also the place for your own context. If you want the tenant on every event and in every job,
write a `ContextPropagator` with your own [header](message.md).

```php
use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Context\Scope;

#[Header('tenant')]
final class TenantHeader
{
    public function __construct(
        public readonly string $tenant,
    ) {
    }
}

final class TenantPropagator implements ContextPropagator
{
    public string|null $tenant = null;

    public function inject(): array
    {
        if ($this->tenant === null) {
            return [];
        }

        return [new TenantHeader($this->tenant)];
    }

    public function extract(array $headers): Scope
    {
        $previous = $this->tenant;

        foreach ($headers as $header) {
            if (!$header instanceof TenantHeader) {
                continue;
            }

            $this->tenant = $header->tenant;
        }

        return new Scope(function () use ($previous): void {
            $this->tenant = $previous;
        });
    }
}
```
Several propagators are combined with the `ChainContextPropagator`.
In the container you register them with the `context_propagators` option.

```php
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\CausationPropagator;
use Patchlevel\EventSourcing\Message\Context\ChainContextPropagator;
use Patchlevel\EventSourcing\Message\Decorator\ContextDecorator;

/** @var CausationContext $causationContext */
$contextPropagator = new ChainContextPropagator([
    new CausationPropagator($causationContext),
    new TenantPropagator(),
]);

$messageDecorator = new ContextDecorator($contextPropagator);
```
## Learn more

* [How to trace a flow with OpenTelemetry](opentelemetry.md)
* [How to decorate messages](message-decorator.md)
* [How to dispatch commands](command-bus.md)
* [How to wrap subscribers with a middleware](subscription.md#subscriber-middleware)
* [How to configure the container](container.md)
