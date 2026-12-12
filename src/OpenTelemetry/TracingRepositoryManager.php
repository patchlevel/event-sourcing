<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\TracerProviderInterface;
use Patchlevel\EventSourcing\Aggregate\AggregateRoot;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Repository\Repository;
use Patchlevel\EventSourcing\Repository\RepositoryManager;

final class TracingRepositoryManager implements RepositoryManager
{
    private readonly Instrumentation $instrumentation;

    public function __construct(
        private readonly RepositoryManager $repositoryManager,
        private readonly AggregateRootRegistry $aggregateRootRegistry,
        TracerProviderInterface|null $tracerProvider = null,
    ) {
        $this->instrumentation = new Instrumentation($tracerProvider);
    }

    /**
     * @param class-string<T> $aggregateClass
     *
     * @return Repository<T>
     *
     * @template T of AggregateRoot
     */
    public function get(string $aggregateClass): Repository
    {
        return new TracingRepository(
            $this->repositoryManager->get($aggregateClass),
            $this->instrumentation,
            $this->aggregateRootRegistry->aggregateName($aggregateClass),
            $aggregateClass,
        );
    }
}
