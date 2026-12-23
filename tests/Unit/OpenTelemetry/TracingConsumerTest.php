<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\OpenTelemetry\TracingConsumer;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[CoversClass(TracingConsumer::class)]
final class TracingConsumerTest extends TestCase
{
    public function testTheEventIsConsumedInASpan(): void
    {
        $provider = new RecordingTracerProvider();
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new EventIdHeader('e1'))
            ->withHeader(new CorrelationHeader('k'));

        $active = null;

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message)->willReturnCallback(
            static function () use (&$active): void {
                $active = Span::getCurrent();
            },
        );

        $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $request->activate();

        try {
            (new TracingConsumer($inner, $provider))->consume($message);
        } finally {
            $scope->detach();
        }

        self::assertCount(2, $provider->spans);
        self::assertSame($provider->spans[1], $active);
        self::assertSame('event_bus consume ProfileVisited', $provider->spans[1]->name);
        self::assertSame(SpanKind::KIND_INTERNAL, $provider->spans[1]->kind);
        self::assertSame($request->getContext(), $provider->spans[1]->parent);
        self::assertSame(
            [
                'patchlevel.event.class' => ProfileVisited::class,
                'messaging.message.id' => 'e1',
                'patchlevel.correlation_id' => 'k',
            ],
            $provider->spans[1]->attributes,
        );
        self::assertTrue($provider->spans[1]->ended);
        self::assertSame(['test', 'patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testAMessageWithoutHeaders(): void
    {
        $provider = new RecordingTracerProvider();
        $message = Message::create(new stdClass());

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message);

        (new TracingConsumer($inner, $provider))->consume($message);

        self::assertCount(1, $provider->spans);
        self::assertSame('event_bus consume stdClass', $provider->spans[0]->name);
        self::assertSame(['patchlevel.event.class' => stdClass::class], $provider->spans[0]->attributes);
    }

    public function testAnErrorIsRecorded(): void
    {
        $provider = new RecordingTracerProvider();
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));
        $error = new RuntimeException('error');

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message)->willThrowException($error);

        try {
            (new TracingConsumer($inner, $provider))->consume($message);
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[0]->status);
        self::assertTrue($provider->spans[0]->ended);
    }

    public function testNoSpanIfTheTracerIsDisabled(): void
    {
        $provider = new RecordingTracerProvider(false);
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message);

        (new TracingConsumer($inner, $provider))->consume($message);

        self::assertSame([], $provider->spans);
    }

    public function testTheGlobalTracerIsUsedByDefault(): void
    {
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message);

        (new TracingConsumer($inner))->consume($message);
    }
}
