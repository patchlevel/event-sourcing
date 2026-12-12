<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Context;

use Closure;

/** A context that was entered and has to be closed again, e.g. at the end of a request or a job. */
final class Scope
{
    private bool $closed = false;

    /** @param (Closure(): void)|null $onClose */
    public function __construct(
        private readonly Closure|null $onClose = null,
    ) {
    }

    /** Closing a scope twice does nothing. If closing fails, the scope stays open. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        if ($this->onClose) {
            ($this->onClose)();
        }

        // a scope that could not be closed can be closed again later
        $this->closed = true;
    }
}
