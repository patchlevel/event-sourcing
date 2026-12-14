<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use Patchlevel\EventSourcing\Aggregate\AggregateRoot;
use Patchlevel\EventSourcing\Identifier\Identifier;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Repository\Repository;

use function sprintf;

/**
 * @internal
 *
 * @template T of AggregateRoot
 * @implements Repository<T>
 */
final class TracingRepository implements Repository
{
    /**
     * @param Repository<T>   $repository
     * @param class-string<T> $aggregateClass
     */
    public function __construct(
        private readonly Repository $repository,
        private readonly Instrumentation $instrumentation,
        private readonly string $aggregateName,
        private readonly string $aggregateClass,
    ) {
    }

    /** @return T */
    public function load(Identifier $id): AggregateRoot
    {
        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            return $this->repository->load($id);
        }

        return Instrumentation::run(
            $this->spanBuilder($tracer, 'load', $id),
            function () use ($id): AggregateRoot {
                $aggregate = $this->repository->load($id);

                Span::getCurrent()->setAttribute('patchlevel.aggregate.playhead', $aggregate->playhead());

                return $aggregate;
            },
        );
    }

    public function has(Identifier $id): bool
    {
        return $this->repository->has($id);
    }

    /** @param T $aggregate */
    public function save(AggregateRoot $aggregate): void
    {
        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            $this->repository->save($aggregate);

            return;
        }

        $builder = $this->spanBuilder($tracer, 'save', $aggregate->aggregateRootId())
            ->setAttribute('patchlevel.aggregate.playhead', $aggregate->playhead());

        Instrumentation::run(
            $builder,
            function () use ($aggregate): void {
                $this->repository->save($aggregate);
            },
            // someone else was faster, the command is usually handled again
            [AggregateOutdated::class => 'aggregate_outdated'],
        );
    }

    private function spanBuilder(TracerInterface $tracer, string $operation, Identifier $id): SpanBuilderInterface
    {
        return $tracer
            ->spanBuilder(sprintf('aggregate %s %s', $this->aggregateName, $operation))
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('patchlevel.aggregate.name', $this->aggregateName)
            ->setAttribute('patchlevel.aggregate.class', $this->aggregateClass)
            ->setAttribute('patchlevel.aggregate.id', $id->toString());
    }
}
