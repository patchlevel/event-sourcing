<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message;

use RuntimeException;
use Throwable;

final class StreamNotRewindable extends RuntimeException
{
    public function __construct(Throwable|null $previous = null)
    {
        parent::__construct(
            'Stream cannot be rewound because the underlying iterator is single-pass.',
            previous: $previous,
        );
    }
}
