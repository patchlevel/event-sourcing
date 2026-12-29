<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Aggregate;

use Patchlevel\Hydrator\Normalizer\ObjectNormalizer;

/**
 * @deprecated since 3.24.0 will be removed with 4.0.0, use micro aggregates instead
 *
 * @experimental
 */
#[ObjectNormalizer]
abstract class BasicChildAggregate implements ChildAggregate
{
    use ChildAggregateBehaviour;
}
