<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\OpenTelemetry\TracingCommandBus;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\CreateProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(TracingCommandBus::class)]
final class TracingCommandBusTest extends TestCase
{
    public function testTheCommandIsHandledInASpan(): void
    {
        $provider = new RecordingTracerProvider();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $active = null;

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willReturnCallback(
            static function () use (&$active): void {
                $active = Span::getCurrent();
            },
        );

        $commandBus = new TracingCommandBus($inner, $provider);
        $commandBus->dispatch($command);

        self::assertCount(1, $provider->spans);
        self::assertSame($provider->spans[0], $active);
        self::assertSame('command CreateProfile', $provider->spans[0]->name);
        self::assertSame(SpanKind::KIND_INTERNAL, $provider->spans[0]->kind);
        self::assertSame(['patchlevel.command.class' => CreateProfile::class], $provider->spans[0]->attributes);
        self::assertNull($provider->spans[0]->parent);
        self::assertTrue($provider->spans[0]->ended);
        self::assertSame(['patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testTheActiveSpanIsTheParent(): void
    {
        $provider = new RecordingTracerProvider();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command);

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            (new TracingCommandBus($inner, $provider))->dispatch($command);
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);
        self::assertSame($request->getContext(), $provider->spans[1]->parent);
    }

    public function testTheCauseOfTheCommandGivesTheIds(): void
    {
        $provider = new RecordingTracerProvider();
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command);

        $commandBus = new TracingCommandBus($inner, $provider, $context);

        $context->run(
            Cause::command($command, 'c1', Cause::external('k', 'request')),
            static fn () => $commandBus->dispatch($command),
        );

        self::assertCount(1, $provider->spans);
        self::assertSame(
            [
                'patchlevel.command.class' => CreateProfile::class,
                'patchlevel.correlation_id' => 'k',
                'patchlevel.message.id' => 'c1',
            ],
            $provider->spans[0]->attributes,
        );
    }

    public function testTheCauseOfSomethingElseGivesNoIds(): void
    {
        $provider = new RecordingTracerProvider();
        $context = new CausationContext();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command);

        $commandBus = new TracingCommandBus($inner, $provider, $context);

        $context->run(Cause::external('k', 'request'), static fn () => $commandBus->dispatch($command));

        self::assertCount(1, $provider->spans);
        self::assertSame(['patchlevel.command.class' => CreateProfile::class], $provider->spans[0]->attributes);
    }

    public function testACommandWithoutNamespace(): void
    {
        $provider = new RecordingTracerProvider();
        $command = new stdClass();

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command);

        (new TracingCommandBus($inner, $provider))->dispatch($command);

        self::assertCount(1, $provider->spans);
        self::assertSame('command stdClass', $provider->spans[0]->name);
    }

    public function testAnErrorIsRecorded(): void
    {
        $provider = new RecordingTracerProvider();
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $error = new RuntimeException('error');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command)->willThrowException($error);

        try {
            (new TracingCommandBus($inner, $provider))->dispatch($command);
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[0]->status);
        self::assertSame([$error], $provider->spans[0]->exceptions);
        self::assertTrue($provider->spans[0]->ended);
    }

    public function testNoSpanIfTheTracerIsDisabled(): void
    {
        $provider = new RecordingTracerProvider(false);
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command);

        (new TracingCommandBus($inner, $provider))->dispatch($command);

        self::assertSame([], $provider->spans);
    }

    public function testTheGlobalTracerIsUsedByDefault(): void
    {
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');

        $inner = $this->createMock(CommandBus::class);
        $inner->expects($this->once())->method('dispatch')->with($command);

        (new TracingCommandBus($inner))->dispatch($command);
    }
}
