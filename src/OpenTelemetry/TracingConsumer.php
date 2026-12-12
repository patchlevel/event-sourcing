<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;

use function strrchr;
use function substr;

/** Creates a span for every event the listeners of the event bus consume. */
final class TracingConsumer implements Consumer
{
    private readonly Instrumentation $instrumentation;

    public function __construct(
        private readonly Consumer $consumer,
        TracerProviderInterface|null $tracerProvider = null,
    ) {
        $this->instrumentation = new Instrumentation($tracerProvider);
    }

    public function consume(Message $message): void
    {
        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            $this->consumer->consume($message);

            return;
        }

        $eventClass = $message->event()::class;
        $shortName = strrchr($eventClass, '\\');

        $builder = $tracer
            ->spanBuilder('event_bus consume ' . ($shortName === false ? $eventClass : substr($shortName, 1)))
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('patchlevel.event.class', $eventClass);

        if ($message->hasHeader(EventIdHeader::class)) {
            $builder->setAttribute('messaging.message.id', $message->header(EventIdHeader::class)->eventId);
        }

        if ($message->hasHeader(CorrelationHeader::class)) {
            $builder->setAttribute('patchlevel.correlation_id', $message->header(CorrelationHeader::class)->id);
        }

        Instrumentation::run($builder, function () use ($message): void {
            $this->consumer->consume($message);
        });
    }
}
