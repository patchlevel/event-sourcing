# OpenTelemetry

A guest checks in with a request, and two seconds later a worker sends the welcome mail.
With [OpenTelemetry](https://opentelemetry.io/) both show up in the same trace: the library creates spans for
commands, queries, aggregates and subscribers and stores the trace with every event,
so a subscriber can continue it later.

The library only requires the `open-telemetry/api` package. Without an SDK the API does nothing:
no spans are created and nothing is stored with the events.
To get traces you have to install and configure the OpenTelemetry SDK and an exporter in your application.

```bash
composer require open-telemetry/sdk open-telemetry/exporter-otlp
```
:::note
The tracing is enabled by default in the [container](container.md). Without the container you have to
[set it up](#setup) yourself.
:::

## Spans

| Span | Kind | Parent |
|------|------|--------|
| `command {Command}` | internal | the active span |
| `query {Query}` | internal | the active span |
| `aggregate {aggregate name} load` | internal | the active span |
| `aggregate {aggregate name} save` | internal | the active span |
| `decision append` | internal | the active span |
| `{subscriber id} process {Event}` | consumer | depends on the [trace parent](#trace-parent) |
| `{subscriber id} failed {Event}` | consumer | depends on the [trace parent](#trace-parent) |
| `event_bus consume {Event}` | internal | the active span |

If something throws, the exception is recorded on the span, the span gets the status error
and the exception is thrown again.

:::note
An `AggregateOutdated` of a save and an `AppendConditionNotMet` of a [decision](dynamic-consistency-boundary.md)
are no errors. Someone else was faster and the [command bus](command-bus.md) usually handles the command again.
The span only gets the event `aggregate_outdated` or `append_condition_not_met`.
If the command fails in the end, its span gets the error.
:::

The spans have these attributes, if the value is known:

| Attribute | Span | Value |
|-----------|------|-------|
| `patchlevel.correlation_id` | all | the correlation id of the [flow](causation.md) |
| `patchlevel.message.id` | command | the id of the command |
| `patchlevel.command.class` | command | the class of the command |
| `patchlevel.query.class` | query | the class of the query |
| `patchlevel.aggregate.name` | aggregate | the name of the aggregate |
| `patchlevel.aggregate.class` | aggregate | the class of the aggregate |
| `patchlevel.aggregate.id` | aggregate | the id of the aggregate |
| `patchlevel.aggregate.playhead` | aggregate | the playhead of the aggregate |
| `patchlevel.event.count` | decision append | the number of events |
| `patchlevel.append_condition` | decision append | whether an append condition is used |
| `messaging.message.id` | subscriber, event bus | the id of the event |
| `patchlevel.causation_id` | subscriber | the id of the cause of the event |
| `patchlevel.event.class` | subscriber, event bus | the class of the event |
| `patchlevel.event.index` | subscriber | the index of the event in the store |
| `patchlevel.event.stream` | subscriber, decision append | the stream of the event |
| `patchlevel.event.playhead` | subscriber | the playhead of the event |
| `patchlevel.subscription.id` | subscriber | the id of the subscription |
| `patchlevel.subscription.group` | subscriber | the group of the subscription |
| `patchlevel.subscription.attempt` | subscriber | the retry attempt of the subscription |

:::tip
The correlation id lives as long as the event, a trace is sampled and usually only kept for a short time.
Search your tracing backend by `patchlevel.correlation_id` to find the traces of a flow.
:::

## Trace header

Every event that is recorded while a span is active gets a `TraceHeader`.
It holds the trace in the format of the W3C trace context.
The active span is usually the one of the save or of the append, so this is the span a subscriber continues.

```php
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;

/** @var Message $message */
$header = $message->header(TraceHeader::class);

$header->traceparent; // 00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01
$header->tracestate; // null or the state of the vendors
```
:::warning
The header name `trace` is reserved.
:::

## Trace parent

When a subscriber processes an event, the span that is active at that moment does not count.
Only the trace that is stored with the event does. So you get the same traces whether the subscriber runs in
the request that recorded the event or in a worker later.

How the span of the subscriber relates to the trace of the event is up to the `TraceParent`:

| Value | Behaviour | Default for |
|-------|-----------|-------------|
| `TraceParent::Child` | The span continues the trace of the event. | the group `processor` |
| `TraceParent::Link` | The span starts a new trace that links to the trace of the event. | everything else |
| `TraceParent::None` | No span is created. | - |

A processor reacts to an event and belongs to the flow that caused it, so it continues the trace.
A projection only follows the events, and it processes them again when it is rebuilt.
So it gets its own trace with a link.

:::note
A subscription that is booting gets no spans at all. Otherwise a new projection would create a span
for every event in the store.
:::

## Setup

All parts use the global tracer provider of OpenTelemetry by default.
You can pass your own `TracerProviderInterface` as an argument to each of them.

```php
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Message\Decorator\ContextDecorator;
use Patchlevel\EventSourcing\OpenTelemetry\TraceParent;
use Patchlevel\EventSourcing\OpenTelemetry\TracePropagator;
use Patchlevel\EventSourcing\OpenTelemetry\TracingCommandBus;
use Patchlevel\EventSourcing\OpenTelemetry\TracingMiddleware;

// adds the trace header to the events
$messageDecorator = new ContextDecorator(new TracePropagator());

// creates a span for every call of a subscriber
$subscriberMiddleware = new TracingMiddleware(
    default: TraceParent::Link,
    groups: ['processor' => TraceParent::Child],
    subscribers: ['welcome_mail' => TraceParent::None],
);

/** @var CommandBus $commandBus */
$commandBus = new TracingCommandBus($commandBus);
```
The `ContextDecorator` is a [message decorator](message-decorator.md), the `TracingMiddleware` is a
[subscriber middleware](subscription.md#subscriber-middleware) of the subscription engine.

If you use the [causation](causation.md) too, combine both propagators and put the `TracingCommandBus`
inside of the `CausationCommandBus`. Then the span of a command knows its id and the correlation id.

```php
use Patchlevel\EventSourcing\Causation\CausationCommandBus;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\CausationPropagator;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Message\Context\ChainContextPropagator;
use Patchlevel\EventSourcing\Message\Decorator\ContextDecorator;
use Patchlevel\EventSourcing\OpenTelemetry\TracePropagator;
use Patchlevel\EventSourcing\OpenTelemetry\TracingCommandBus;

$causationContext = new CausationContext();

$messageDecorator = new ContextDecorator(
    new ChainContextPropagator([
        new CausationPropagator($causationContext),
        new TracePropagator(),
    ]),
);

/** @var CommandBus $commandBus */
$commandBus = new CausationCommandBus(
    new TracingCommandBus($commandBus, null, $causationContext),
    $causationContext,
);
```
The [repository manager](repository.md), the [query bus](query-bus.md) and the event appender of a
[decision](dynamic-consistency-boundary.md) have a decorator each.

```php
use Patchlevel\EventSourcing\DecisionModel\EventAppender;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\OpenTelemetry\TracingEventAppender;
use Patchlevel\EventSourcing\OpenTelemetry\TracingQueryBus;
use Patchlevel\EventSourcing\OpenTelemetry\TracingRepositoryManager;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\Repository\RepositoryManager;

/**
 * @var RepositoryManager $repositoryManager
 * @var AggregateRootRegistry $aggregateRootRegistry
 */
$repositoryManager = new TracingRepositoryManager($repositoryManager, $aggregateRootRegistry);

/** @var QueryBus $queryBus */
$queryBus = new TracingQueryBus($queryBus);

/** @var EventAppender $eventAppender */
$eventAppender = new TracingEventAppender($eventAppender);
```
For the [event bus](event-bus.md) there is the `TracingConsumer`.

```php
use Patchlevel\EventSourcing\EventBus\DefaultConsumer;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;
use Patchlevel\EventSourcing\OpenTelemetry\TracingConsumer;

/** @var iterable<object> $listeners */
$eventBus = new DefaultEventBus(
    new TracingConsumer(DefaultConsumer::create($listeners)),
);
```
With the [container](container.md) you only need the configuration.

```php
use Patchlevel\EventSourcing\Container\Factory;

$container = Factory::create([
    'connection' => ['url' => 'pdo-pgsql://user:secret@localhost/app'],
    'opentelemetry' => [
        'enabled' => true, // default, false turns it off
        'tracer_provider' => null, // the id of your tracer provider service, null for the global one
        'trace_parent' => [
            'default' => 'link',
            'groups' => ['processor' => 'child'],
            'subscribers' => ['welcome_mail' => 'none'],
        ],
    ],
]);
```
:::warning
The `groups` replace the default as a whole. If you configure your own groups and processors should
still continue the trace, the group `processor` has to be one of them.
:::

:::note
The `TracePropagator` is part of the `ContextPropagator` of the container.
If you [propagate the context](causation.md#propagation) into a queue, the trace is carried along.
:::

## Learn more

* [How to follow a flow with the causation](causation.md)
* [How to dispatch queries](query-bus.md)
* [How to wrap subscribers with a middleware](subscription.md#subscriber-middleware)
* [How to decorate messages](message-decorator.md)
* [How to configure the container](container.md)
