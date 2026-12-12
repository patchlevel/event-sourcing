<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Subscription\Engine;

use Closure;

use function array_reverse;
use function array_values;
use function is_array;
use function iterator_to_array;

/**
 * Shared by everything that calls a subscriber with a message, so a middleware sees all of these calls.
 *
 * @internal
 */
final class SubscriberMiddlewareChain
{
    /** @var list<SubscriberMiddleware> the innermost middleware first */
    private readonly array $middlewares;

    /** @param iterable<SubscriberMiddleware> $middlewares the first one is the outermost */
    public function __construct(iterable $middlewares = [])
    {
        $this->middlewares = array_reverse(
            // the keys of an iterator are not unique, e.g. with yield from
            array_values(is_array($middlewares) ? $middlewares : iterator_to_array($middlewares, false)),
        );
    }

    /** Allows the caller to skip the closure for the call if there is nothing to wrap. */
    public function isEmpty(): bool
    {
        return $this->middlewares === [];
    }

    /** @param Closure(): void $subscriber calls the subscriber */
    public function run(SubscriberCall $call, Closure $subscriber): void
    {
        $next = $subscriber;

        foreach ($this->middlewares as $middleware) {
            $next = static function () use ($middleware, $call, $next): void {
                $middleware->handle($call, $next);
            };
        }

        $next();
    }
}
