<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Ramsey\Uuid\Uuid;

/**
 * Makes the dispatched command the cause of everything its handler does. It has to be the outermost command bus, so
 * a command that is retried keeps its id.
 */
final class CausationCommandBus implements CommandBus
{
    public function __construct(
        private readonly CommandBus $commandBus,
        private readonly CausationContext $context,
    ) {
    }

    public function dispatch(object $command): void
    {
        $current = $this->context->current();

        // someone opened the cause of this command already, to give the command a certain id
        if ($current?->isFor($command)) {
            $this->commandBus->dispatch($command);

            return;
        }

        $this->context->run(
            Cause::command($command, Uuid::uuid7()->toString(), $current),
            function () use ($command): void {
                $this->commandBus->dispatch($command);
            },
        );
    }
}
