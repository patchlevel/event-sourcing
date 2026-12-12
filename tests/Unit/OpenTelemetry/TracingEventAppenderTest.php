<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\DecisionModel\EventAppender;
use Patchlevel\EventSourcing\OpenTelemetry\TracingEventAppender;
use Patchlevel\EventSourcing\Store\AppendCondition;
use Patchlevel\EventSourcing\Store\AppendConditionNotMet;
use Patchlevel\EventSourcing\Store\Query;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(TracingEventAppender::class)]
final class TracingEventAppenderTest extends TestCase
{
    public function testTheEventsAreAppendedInASpan(): void
    {
        $provider = new RecordingTracerProvider();
        $events = [
            new ProfileVisited(ProfileId::fromString('1')),
            new ProfileVisited(ProfileId::fromString('2')),
        ];
        $condition = new AppendCondition(new Query(), 5);

        $active = null;

        $inner = $this->createMock(EventAppender::class);
        $inner->expects($this->once())->method('append')->with($events, $condition, 'bookings')->willReturnCallback(
            static function () use (&$active): void {
                $active = Span::getCurrent();
            },
        );

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            (new TracingEventAppender($inner, $provider))->append($events, $condition, 'bookings');
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);
        self::assertSame($provider->spans[1], $active);
        self::assertSame('decision append', $provider->spans[1]->name);
        self::assertSame(SpanKind::KIND_INTERNAL, $provider->spans[1]->kind);
        self::assertSame($request->getContext(), $provider->spans[1]->parent);
        self::assertSame(
            [
                'patchlevel.event.count' => 2,
                'patchlevel.append_condition' => true,
                'patchlevel.event.stream' => 'bookings',
            ],
            $provider->spans[1]->attributes,
        );
        self::assertTrue($provider->spans[1]->ended);
        self::assertSame(['test', 'patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testWithoutConditionAndStream(): void
    {
        $provider = new RecordingTracerProvider();
        $events = [new ProfileVisited(ProfileId::fromString('1'))];

        $inner = $this->createMock(EventAppender::class);
        $inner->expects($this->once())->method('append')->with($events, null, null);

        (new TracingEventAppender($inner, $provider))->append($events);

        self::assertCount(1, $provider->spans);
        self::assertSame(
            ['patchlevel.event.count' => 1, 'patchlevel.append_condition' => false],
            $provider->spans[0]->attributes,
        );
    }

    public function testAConditionThatIsNotMetIsAnEventAndNoError(): void
    {
        $provider = new RecordingTracerProvider();
        $events = [new ProfileVisited(ProfileId::fromString('1'))];
        $condition = new AppendCondition(new Query());
        $error = new AppendConditionNotMet($condition);

        $inner = $this->createMock(EventAppender::class);
        $inner->expects($this->once())->method('append')->with($events, $condition, null)->willThrowException($error);

        try {
            (new TracingEventAppender($inner, $provider))->append($events, $condition);
            self::fail('exception expected');
        } catch (AppendConditionNotMet $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(['append_condition_not_met'], $provider->spans[0]->events);
        self::assertNull($provider->spans[0]->status);
        self::assertSame([], $provider->spans[0]->exceptions);
        self::assertTrue($provider->spans[0]->ended);
    }

    public function testAnErrorIsRecorded(): void
    {
        $provider = new RecordingTracerProvider();
        $events = [new ProfileVisited(ProfileId::fromString('1'))];
        $error = new RuntimeException('error');

        $inner = $this->createMock(EventAppender::class);
        $inner->expects($this->once())->method('append')->with($events, null, null)->willThrowException($error);

        try {
            (new TracingEventAppender($inner, $provider))->append($events);
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[0]->status);
        self::assertSame([$error], $provider->spans[0]->exceptions);
        self::assertSame([], $provider->spans[0]->events);
    }

    public function testNoSpanIfTheTracerIsDisabled(): void
    {
        $provider = new RecordingTracerProvider(false);
        $events = [new ProfileVisited(ProfileId::fromString('1'))];
        $condition = new AppendCondition(new Query());

        $inner = $this->createMock(EventAppender::class);
        $inner->expects($this->once())->method('append')->with($events, $condition, 'bookings');

        (new TracingEventAppender($inner, $provider))->append($events, $condition, 'bookings');

        self::assertSame([], $provider->spans);
    }

    public function testTheGlobalTracerIsUsedByDefault(): void
    {
        $events = [new ProfileVisited(ProfileId::fromString('1'))];

        $inner = $this->createMock(EventAppender::class);
        $inner->expects($this->once())->method('append')->with($events, null, null);

        (new TracingEventAppender($inner))->append($events);
    }
}
