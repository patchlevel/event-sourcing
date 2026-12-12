<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Causation;

use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Subscription\Subscriber\EventEmitter\EventEmitter;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\PaymentRequested;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\StockReserved;

#[Processor('inventory')]
final class InventoryProcessor
{
    #[Subscribe(PaymentRequested::class)]
    public function onPaymentRequested(PaymentRequested $event, EventEmitter $emitter): void
    {
        $emitter->emit([new StockReserved($event->orderId)]);
    }
}
