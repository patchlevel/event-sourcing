<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Aggregate;

use Patchlevel\Hydrator\Attribute\Ignore;

/**
 * @deprecated since 3.24.0 will be removed with 4.0.0, use micro aggregates instead
 *
 * @experimental
 */
trait ChildAggregateBehaviour
{
    /** @var callable(object $event): void */
    #[Ignore]
    private $recorder;

    protected function recordThat(object $event): void
    {
        ($this->recorder)($event);
    }

    /** @param callable(object $event): void $recorder */
    public function setRecorder(callable $recorder): void
    {
        $this->recorder = $recorder;
    }
}
