<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Subscription\Engine;

use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadata;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Throwable;

/** The call of a subscriber for one message, as a subscriber middleware sees it. */
final class SubscriberCall
{
    public function __construct(
        public readonly Message $message,
        public readonly Subscription $subscription,
        public readonly SubscriberMetadata $metadata,
        public readonly SubscriberCallType $type = SubscriberCallType::Subscribe,
        /** The error the subscription failed with, only set for the failed method. */
        public readonly Throwable|null $throwable = null,
    ) {
    }
}
