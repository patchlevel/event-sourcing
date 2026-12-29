<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Attribute;

use Attribute;

/**
 * @deprecated since 3.24.0 will be removed with 4.0.0, use micro aggregates instead
 *
 * @experimental
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class ChildAggregate
{
}
