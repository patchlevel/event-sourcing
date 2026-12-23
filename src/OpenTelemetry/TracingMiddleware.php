<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use Closure;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\IndexHeader;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCallType;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;

use function sprintf;
use function strrchr;
use function substr;

/**
 * Creates a span for every call of a subscriber. Its parent is never the span that is active at that moment, only
 * the trace that is stored with the event counts: so it makes no difference whether the subscriber runs in the
 * process that recorded the event or in a worker later.
 *
 * A subscription that is booting gets no spans, it processes the whole history.
 */
final class TracingMiddleware implements SubscriberMiddleware
{
    private readonly Instrumentation $instrumentation;

    /**
     * @param array<string, TraceParent> $groups      by the group of the subscription
     * @param array<string, TraceParent> $subscribers by the id of the subscriber, wins over its group
     */
    public function __construct(
        TracerProviderInterface|null $tracerProvider = null,
        private readonly TraceParent $default = TraceParent::Link,
        private readonly array $groups = ['processor' => TraceParent::Child],
        private readonly array $subscribers = [],
    ) {
        $this->instrumentation = new Instrumentation($tracerProvider);
    }

    public function handle(SubscriberCall $call, Closure $next): void
    {
        $subscription = $call->subscription;

        $traceParent = $this->subscribers[$subscription->subscriberId()]
            ?? $this->groups[$subscription->group()]
            ?? $this->default;

        if ($traceParent === TraceParent::None || $subscription->isBooting()) {
            $next();

            return;
        }

        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            $next();

            return;
        }

        $message = $call->message;
        $eventClass = $message->event()::class;
        $shortName = strrchr($eventClass, '\\');

        $builder = $tracer
            ->spanBuilder(sprintf(
                '%s %s %s',
                $subscription->subscriberId(),
                $call->type === SubscriberCallType::Failed ? 'failed' : 'process',
                $shortName === false ? $eventClass : substr($shortName, 1),
            ))
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent(false)
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('patchlevel.subscription.id', $subscription->id())
            ->setAttribute('patchlevel.subscription.group', $subscription->group())
            ->setAttribute('patchlevel.subscription.attempt', $subscription->retryAttempt())
            ->setAttribute('patchlevel.event.class', $eventClass);

        if ($message->hasHeader(TraceHeader::class)) {
            $context = self::context($message->header(TraceHeader::class));

            if ($traceParent === TraceParent::Child) {
                $builder->setParent($context);
            } else {
                $builder->addLink(Span::fromContext($context)->getContext());
            }
        }

        if ($message->hasHeader(EventIdHeader::class)) {
            $builder->setAttribute('messaging.message.id', $message->header(EventIdHeader::class)->eventId);
        }

        if ($message->hasHeader(CorrelationHeader::class)) {
            $builder->setAttribute('patchlevel.correlation_id', $message->header(CorrelationHeader::class)->id);
        }

        if ($message->hasHeader(CausationHeader::class)) {
            $builder->setAttribute('patchlevel.causation_id', $message->header(CausationHeader::class)->id);
        }

        if ($message->hasHeader(IndexHeader::class)) {
            $builder->setAttribute('patchlevel.event.index', $message->header(IndexHeader::class)->index);
        }

        if ($message->hasHeader(StreamNameHeader::class)) {
            $builder->setAttribute('patchlevel.event.stream', $message->header(StreamNameHeader::class)->streamName);
        }

        if ($message->hasHeader(PlayheadHeader::class)) {
            $builder->setAttribute('patchlevel.event.playhead', $message->header(PlayheadHeader::class)->playhead);
        }

        Instrumentation::run($builder, $next);
    }

    /** A root context with the trace of the header as its span, the root context itself if the header is invalid. */
    private static function context(TraceHeader $header): ContextInterface
    {
        $carrier = [TraceContextPropagator::TRACEPARENT => $header->traceparent];

        if ($header->tracestate !== null) {
            $carrier[TraceContextPropagator::TRACESTATE] = $header->tracestate;
        }

        return TraceContextPropagator::getInstance()->extract($carrier, null, Context::getRoot());
    }
}
