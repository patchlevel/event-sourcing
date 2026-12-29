<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Store\Criteria;

/** @deprecated since 3.24.0 will be removed with 4.0.0, use StreamCriterion instead */
final class AggregateIdCriterion
{
    public function __construct(
        public readonly string $aggregateId,
    ) {
    }
}
