<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Patchlevel\EventSourcing\DecisionModel\EventAppender;
use Patchlevel\EventSourcing\Store\AppendCondition;
use Patchlevel\EventSourcing\Store\AppendConditionNotMet;

use function count;

/** @experimental */
final class TracingEventAppender implements EventAppender
{
    private readonly Instrumentation $instrumentation;

    public function __construct(
        private readonly EventAppender $eventAppender,
        TracerProviderInterface|null $tracerProvider = null,
    ) {
        $this->instrumentation = new Instrumentation($tracerProvider);
    }

    /** @param list<object> $events */
    public function append(
        array $events,
        AppendCondition|null $appendCondition = null,
        string|null $streamName = null,
    ): void {
        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            $this->eventAppender->append($events, $appendCondition, $streamName);

            return;
        }

        $builder = $tracer
            ->spanBuilder('decision append')
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('patchlevel.event.count', count($events))
            ->setAttribute('patchlevel.append_condition', $appendCondition !== null);

        if ($streamName !== null) {
            $builder->setAttribute('patchlevel.event.stream', $streamName);
        }

        Instrumentation::run(
            $builder,
            function () use ($events, $appendCondition, $streamName): void {
                $this->eventAppender->append($events, $appendCondition, $streamName);
            },
            // someone else was faster, the decision is usually made again
            [AppendConditionNotMet::class => 'append_condition_not_met'],
        );
    }
}
