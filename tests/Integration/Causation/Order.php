<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Causation;

use Patchlevel\EventSourcing\Aggregate\BasicAggregateRoot;
use Patchlevel\EventSourcing\Attribute\Aggregate;
use Patchlevel\EventSourcing\Attribute\Apply;
use Patchlevel\EventSourcing\Attribute\Handle;
use Patchlevel\EventSourcing\Attribute\Id;
use Patchlevel\EventSourcing\Tests\Integration\BasicImplementation\ProfileId;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Command\PlaceOrder;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Command\SendConfirmation;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\ConfirmationSent;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\OrderPlaced;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\PaymentRequested;

#[Aggregate('order')]
final class Order extends BasicAggregateRoot
{
    #[Id]
    private ProfileId $id;

    #[Handle]
    public static function place(PlaceOrder $command): self
    {
        $self = new self();
        $self->recordThat(new OrderPlaced($command->orderId));
        $self->recordThat(new PaymentRequested($command->orderId));

        return $self;
    }

    #[Handle]
    public function sendConfirmation(SendConfirmation $command): void
    {
        $this->recordThat(new ConfirmationSent($this->id));
    }

    #[Apply]
    protected function applyOrderPlaced(OrderPlaced $event): void
    {
        $this->id = $event->orderId;
    }

    #[Apply]
    protected function applyPaymentRequested(PaymentRequested $event): void
    {
    }

    #[Apply]
    protected function applyConfirmationSent(ConfirmationSent $event): void
    {
    }
}
