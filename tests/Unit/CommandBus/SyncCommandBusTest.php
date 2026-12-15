<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\CommandBus;

use Patchlevel\EventSourcing\Attribute\Handle;
use Patchlevel\EventSourcing\CommandBus\HandlerDescriptor;
use Patchlevel\EventSourcing\CommandBus\HandlerNotFound;
use Patchlevel\EventSourcing\CommandBus\HandlerProvider;
use Patchlevel\EventSourcing\CommandBus\MultipleHandlersFound;
use Patchlevel\EventSourcing\CommandBus\ServiceHandlerProvider;
use Patchlevel\EventSourcing\CommandBus\SyncCommandBus;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\BaseCommand;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileWithInheritanceHandler;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\SomeCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SyncCommandBus::class)]
final class SyncCommandBusTest extends TestCase
{
    public function testHandlerNotFound(): void
    {
        $command = new class {
        };

        $handlerProvider = $this->createMock(HandlerProvider::class);
        $handlerProvider->expects($this->once())->method('handlerForCommand')->with($command::class)->willReturn([]);

        $commandBus = new SyncCommandBus($handlerProvider);

        $this->expectException(HandlerNotFound::class);

        $commandBus->dispatch($command);
    }

    public function testMultipleHandlersFound(): void
    {
        $command = new class {
        };

        $handlerProvider = $this->createMock(HandlerProvider::class);
        $handlerProvider->expects($this->once())->method('handlerForCommand')->with($command::class)->willReturn([
            new HandlerDescriptor(static fn () => null),
            new HandlerDescriptor(static fn () => null),
        ]);

        $commandBus = new SyncCommandBus($handlerProvider);

        $this->expectException(MultipleHandlersFound::class);

        $commandBus->dispatch($command);
    }

    public function testMultipleServiceHandlersFoundByInheritance(): void
    {
        $command = new class extends BaseCommand implements SomeCommand {
        };

        $service = new class {
            #[Handle]
            public function handleInterface(SomeCommand $command): void
            {
            }

            #[Handle]
            public function handleAbstract(BaseCommand $command): void
            {
            }
        };

        $commandBus = new SyncCommandBus(new ServiceHandlerProvider([$service]));

        $this->expectException(MultipleHandlersFound::class);

        $commandBus->dispatch($command);
    }

    public function testMultipleAggregateHandlersFoundByInheritance(): void
    {
        $command = new class extends BaseCommand implements SomeCommand {
        };

        $repositoryManager = $this->createMock(RepositoryManager::class);
        $repositoryManager->expects($this->never())->method('get');

        $commandBus = SyncCommandBus::createForAggregateHandlers(
            new AggregateRootRegistry(['profile' => ProfileWithInheritanceHandler::class]),
            $repositoryManager,
        );

        $this->expectException(MultipleHandlersFound::class);

        $commandBus->dispatch($command);
    }

    public function testMultipleHandlersFoundByInheritanceWithIterable(): void
    {
        $command = new class extends BaseCommand implements SomeCommand {
        };

        $service = new class {
            #[Handle]
            public function handleInterface(SomeCommand $command): void
            {
            }

            #[Handle]
            public function handleAbstract(BaseCommand $command): void
            {
            }
        };

        $commandBus = new SyncCommandBus([new ServiceHandlerProvider([$service])]);

        $this->expectException(MultipleHandlersFound::class);

        $commandBus->dispatch($command);
    }

    public function testMultipleHandlersFoundByInheritanceAcrossProviders(): void
    {
        $command = new class extends BaseCommand implements SomeCommand {
        };

        $interfaceService = new class {
            #[Handle]
            public function handleInterface(SomeCommand $command): void
            {
            }
        };

        $abstractService = new class {
            #[Handle]
            public function handleAbstract(BaseCommand $command): void
            {
            }
        };

        $commandBus = new SyncCommandBus([
            new ServiceHandlerProvider([$interfaceService]),
            new ServiceHandlerProvider([$abstractService]),
        ]);

        $this->expectException(MultipleHandlersFound::class);

        $commandBus->dispatch($command);
    }

    public function testHandleSuccess(): void
    {
        $command = new class {
        };

        $handler = new class {
            public object|null $command = null;

            public function __invoke(object $command): void
            {
                $this->command = $command;
            }
        };

        $handlerProvider = $this->createMock(HandlerProvider::class);
        $handlerProvider->expects($this->once())->method('handlerForCommand')->with($command::class)->willReturn([
            new HandlerDescriptor($handler),
        ]);

        $commandBus = new SyncCommandBus($handlerProvider);

        $commandBus->dispatch($command);

        self::assertSame($command, $handler->command);
    }
}
