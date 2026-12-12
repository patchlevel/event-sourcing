<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Subscription\Engine;

use Closure;

/**
 * Wraps the call of a subscriber for one message: the call of its subscribe methods, and the call of its failed
 * method with the message the subscription finally failed on.
 *
 * The middleware is not called if the subscriber has no subscribe method for the event, if a listener stopped the
 * subscription before the message, or if the message is only routed into the inbox of a partition. The methods of a
 * subscriber that get no message (setup, teardown, cleanup and batch methods) are not wrapped.
 */
interface SubscriberMiddleware
{
    /**
     * An exception thrown by the subscriber passes through the middleware. An exception thrown by the middleware
     * itself is handled like one of the subscriber.
     *
     * @param Closure(): void $next calls the remaining middlewares and then the subscriber
     */
    public function handle(SubscriberCall $call, Closure $next): void;
}
