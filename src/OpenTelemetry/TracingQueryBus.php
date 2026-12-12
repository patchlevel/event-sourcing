<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Patchlevel\EventSourcing\QueryBus\QueryBus;

use function strrchr;
use function substr;

final class TracingQueryBus implements QueryBus
{
    private readonly Instrumentation $instrumentation;

    public function __construct(
        private readonly QueryBus $queryBus,
        TracerProviderInterface|null $tracerProvider = null,
    ) {
        $this->instrumentation = new Instrumentation($tracerProvider);
    }

    public function dispatch(object $query): mixed
    {
        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            return $this->queryBus->dispatch($query);
        }

        $shortName = strrchr($query::class, '\\');

        $builder = $tracer
            ->spanBuilder('query ' . ($shortName === false ? $query::class : substr($shortName, 1)))
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('patchlevel.query.class', $query::class);

        return Instrumentation::run($builder, fn (): mixed => $this->queryBus->dispatch($query));
    }
}
