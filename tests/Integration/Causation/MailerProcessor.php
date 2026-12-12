<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Causation;

use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Container\Container;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Command\SendConfirmation;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\OrderPlaced;

#[Processor('mailer')]
final class MailerProcessor
{
    /** @param Container $container the command bus depends on the subscribers if they run sync */
    public function __construct(
        private readonly Container $container,
    ) {
    }

    #[Subscribe(OrderPlaced::class)]
    public function onOrderPlaced(OrderPlaced $event): void
    {
        $commandBus = $this->container->get(CommandBus::class);

        $commandBus->dispatch(new SendConfirmation($event->orderId));
    }
}
