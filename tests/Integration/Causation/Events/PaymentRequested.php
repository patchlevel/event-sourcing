<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Causation\Events;

use Patchlevel\EventSourcing\Attribute\Event;
use Patchlevel\EventSourcing\Tests\Integration\BasicImplementation\ProfileId;

#[Event('order.payment_requested')]
final class PaymentRequested
{
    public function __construct(
        public ProfileId $orderId,
    ) {
    }
}
