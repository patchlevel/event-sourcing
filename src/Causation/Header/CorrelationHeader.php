<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation\Header;

/**
 * The id of the flow a message belongs to: everything that follows from one external trigger.
 *
 * @immutable
 */
final class CorrelationHeader
{
    public function __construct(
        public readonly string $id,
    ) {
    }
}
