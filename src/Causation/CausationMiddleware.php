<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Closure;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;

/** Makes the processed event the cause of everything the subscriber does with it. */
final class CausationMiddleware implements SubscriberMiddleware
{
    public function __construct(
        private readonly CausationContext $context,
    ) {
    }

    public function handle(SubscriberCall $call, Closure $next): void
    {
        if (!$call->message->hasHeader(EventIdHeader::class)) {
            $next();

            return;
        }

        // the partitions of a subscriber are the same handler
        $this->context->run(Cause::event($call->message, $call->subscription->subscriberId()), $next);
    }
}
