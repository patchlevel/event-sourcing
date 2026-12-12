<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation\Header;

use Patchlevel\EventSourcing\Causation\CauseType;

/**
 * The direct cause of a message, and the chain of its ancestors up to the first persisted one.
 *
 * @immutable
 */
final class CausationHeader
{
    public function __construct(
        public readonly string $id,
        public readonly CauseType $type,
        public readonly string|null $name = null,
        public readonly string|null $handler = null,
        public readonly self|null $parent = null,
    ) {
    }
}
