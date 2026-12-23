<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\CausationCommandBus;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\CreateProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(CausationCommandBus::class)]
final class CausationCommandBusTest extends TestCase
{
    public function testTheCommandIsTheCauseWhileItIsHandled(): void
    {
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $current = null;

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willReturnCallback(
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        $commandBus = new CausationCommandBus($inner, $context);
        $commandBus->dispatch($command);

        self::assertInstanceOf(Cause::class, $current);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $current->id,
        );
        self::assertSame($current->id, $current->correlationId);
        self::assertSame(CauseType::Command, $current->type);
        self::assertSame(CreateProfile::class, $current->name);
        self::assertNull($current->parent);
        self::assertTrue($current->isFor($command));
        self::assertNull($context->current());
    }

    public function testTheCurrentCauseIsTheParentOfTheCommand(): void
    {
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $parent = Cause::external('k', 'request');

        $current = null;

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willReturnCallback(
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        $scope = $context->enter($parent);

        $commandBus = new CausationCommandBus($inner, $context);
        $commandBus->dispatch($command);

        self::assertInstanceOf(Cause::class, $current);
        self::assertNotSame('k', $current->id);
        self::assertSame('k', $current->correlationId);
        self::assertSame($parent, $current->parent);
        self::assertSame($parent, $context->current());

        $scope->close();
    }

    public function testACauseThatWasOpenedForTheCommandIsKept(): void
    {
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $cause = Cause::command($command, 'given');

        $current = null;

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willReturnCallback(
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        $commandBus = new CausationCommandBus($inner, $context);
        $context->run($cause, static fn () => $commandBus->dispatch($command));

        self::assertSame($cause, $current);
    }

    public function testACauseOfAnotherCommandIsTheParent(): void
    {
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $cause = Cause::command(new CreateProfile(ProfileId::fromString('1'), 'name'), 'other');

        $current = null;

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willReturnCallback(
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        $commandBus = new CausationCommandBus($inner, $context);
        $context->run($cause, static fn () => $commandBus->dispatch($command));

        self::assertInstanceOf(Cause::class, $current);
        self::assertNotSame('other', $current->id);
        self::assertSame('other', $current->correlationId);
        self::assertSame($cause, $current->parent);
        self::assertTrue($current->isFor($command));
    }

    public function testTheCauseIsClosedIfTheHandlerThrows(): void
    {
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $error = new RuntimeException('error');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willThrowException($error);

        $commandBus = new CausationCommandBus($inner, $context);

        try {
            $commandBus->dispatch($command);
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertNull($context->current());
    }

    public function testEveryDispatchGetsItsOwnId(): void
    {
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $ids = [];

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->exactly(2))->method('dispatch')->with($command)->willReturnCallback(
            static function () use ($context, &$ids): void {
                $ids[] = $context->current()?->id;
            },
        );

        $commandBus = new CausationCommandBus($inner, $context);
        $commandBus->dispatch($command);
        $commandBus->dispatch($command);

        self::assertCount(2, $ids);
        self::assertNotSame($ids[0], $ids[1]);
    }
}
