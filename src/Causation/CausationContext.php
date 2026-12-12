<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Closure;
use Patchlevel\EventSourcing\Message\Context\Scope;

use function array_key_last;
use function array_pop;
use function array_slice;
use function count;

/**
 * Knows what causes the messages that are created right now. One instance has to be shared by everything that opens
 * a cause and by everything that reads it.
 *
 * The causes are a stack that is not aware of fibers or coroutines.
 */
final class CausationContext
{
    /** @var list<Cause> */
    private array $stack = [];

    public function current(): Cause|null
    {
        if ($this->stack === []) {
            return null;
        }

        return $this->stack[array_key_last($this->stack)];
    }

    /**
     * The cause is only open while the callback runs, also if it throws.
     *
     * @param Closure(): T $callback
     *
     * @return T
     *
     * @template T
     */
    public function run(Cause $cause, Closure $callback): mixed
    {
        $depth = count($this->stack);
        $this->stack[] = $cause;

        try {
            return $callback();
        } finally {
            $this->stack = array_slice($this->stack, 0, $depth);
        }
    }

    /**
     * Opens a cause until the scope is closed. Only for a lifecycle that can not be wrapped in a callback, like a
     * request, a console command or a job. The scopes have to be closed in the reverse order.
     */
    public function enter(Cause $cause): Scope
    {
        $this->stack[] = $cause;
        $depth = count($this->stack);

        return new Scope(function () use ($cause, $depth): void {
            // the context was reset in the meantime
            if (count($this->stack) < $depth || $this->stack[$depth - 1] !== $cause) {
                return;
            }

            if (count($this->stack) > $depth) {
                throw new ScopeNotClosedInOrder($cause);
            }

            array_pop($this->stack);
        });
    }

    /** Closes all causes. A safety net for long running processes, e.g. between two requests or two jobs. */
    public function reset(): void
    {
        $this->stack = [];
    }
}
