<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\OpenTelemetry\TracingQueryBus;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\QueryProfile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(TracingQueryBus::class)]
final class TracingQueryBusTest extends TestCase
{
    public function testTheQueryIsAnsweredInASpan(): void
    {
        $provider = new RecordingTracerProvider();
        $query = new QueryProfile(ProfileId::fromString('1'));

        $active = null;

        $inner = $this->createMock(QueryBus::class);
        $inner->expects($this->once())->method('dispatch')->with($query)->willReturnCallback(
            static function () use (&$active): string {
                $active = Span::getCurrent();

                return 'answer';
            },
        );

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            $result = (new TracingQueryBus($inner, $provider))->dispatch($query);
        } finally {
            $scope->detach();
        }

        self::assertSame('answer', $result);
        self::assertCount(2, $provider->spans);
        self::assertSame($provider->spans[1], $active);
        self::assertSame('query QueryProfile', $provider->spans[1]->name);
        self::assertSame(SpanKind::KIND_INTERNAL, $provider->spans[1]->kind);
        self::assertSame($request->getContext(), $provider->spans[1]->parent);
        self::assertSame(['patchlevel.query.class' => QueryProfile::class], $provider->spans[1]->attributes);
        self::assertTrue($provider->spans[1]->ended);
        self::assertSame(['test', 'patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testAQueryWithoutNamespace(): void
    {
        $provider = new RecordingTracerProvider();
        $query = new stdClass();

        $inner = $this->createMock(QueryBus::class);
        $inner->expects($this->once())->method('dispatch')->with($query)->willReturn(null);

        (new TracingQueryBus($inner, $provider))->dispatch($query);

        self::assertCount(1, $provider->spans);
        self::assertSame('query stdClass', $provider->spans[0]->name);
    }

    public function testAnErrorIsRecorded(): void
    {
        $provider = new RecordingTracerProvider();
        $query = new QueryProfile(ProfileId::fromString('1'));
        $error = new RuntimeException('error');

        $inner = $this->createMock(QueryBus::class);
        $inner->expects($this->once())->method('dispatch')->with($query)->willThrowException($error);

        try {
            (new TracingQueryBus($inner, $provider))->dispatch($query);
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
        $query = new QueryProfile(ProfileId::fromString('1'));

        $inner = $this->createMock(QueryBus::class);
        $inner->expects($this->once())->method('dispatch')->with($query)->willReturn('answer');

        self::assertSame('answer', (new TracingQueryBus($inner, $provider))->dispatch($query));
        self::assertSame([], $provider->spans);
    }

    public function testTheGlobalTracerIsUsedByDefault(): void
    {
        $query = new QueryProfile(ProfileId::fromString('1'));

        $inner = $this->createMock(QueryBus::class);
        $inner->expects($this->once())->method('dispatch')->with($query)->willReturn('answer');

        self::assertSame('answer', (new TracingQueryBus($inner))->dispatch($query));
    }
}
