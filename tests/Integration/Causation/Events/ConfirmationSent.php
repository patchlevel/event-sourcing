<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Causation\Events;

use Patchlevel\EventSourcing\Attribute\Event;
use Patchlevel\EventSourcing\Tests\Integration\BasicImplementation\ProfileId;

#[Event('order.confirmation_sent')]
final class ConfirmationSent
{
    public function __construct(
        public ProfileId $orderId,
    ) {
    }
}
