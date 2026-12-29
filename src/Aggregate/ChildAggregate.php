<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Aggregate;

/**
 * @deprecated since 3.24.0 will be removed with 4.0.0, use micro aggregates instead
 *
 * @experimental
 */
interface ChildAggregate
{
    /** @param callable(object $event): void $recorder */
    public function setRecorder(callable $recorder): void;
}
