<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceState;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;
use Patchlevel\EventSourcing\OpenTelemetry\TraceDecorator;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TraceDecorator::class)]
#[CoversClass(TraceHeader::class)]
final class TraceDecoratorTest extends TestCase
{
    public function testAddsNothingWithoutAnActiveSpan(): void
    {
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));

        self::assertSame($message, (new TraceDecorator())($message));
    }

    public function testAddsTheActiveSpan(): void
    {
        $eventId = new EventIdHeader('e1');

        $provider = new RecordingTracerProvider();
        $span = $provider->getTracer('test')->spanBuilder('test')->startSpan();
        $scope = $span->activate();

        try {
            $message = (new TraceDecorator())(
                Message::create(new ProfileVisited(ProfileId::fromString('1')))->withHeader($eventId),
            );
        } finally {
            $scope->detach();
        }

        self::assertEquals(
            [$eventId, new TraceHeader('00-00000000000000000000000000000001-0000000000000001-01')],
            $message->headers(),
        );
    }

    public function testAddsTheTraceState(): void
    {
        $span = Span::wrap(SpanContext::create(
            '0af7651916cd43dd8448eb211c80319c',
            'b7ad6b7169203331',
            1,
            new TraceState('vendor=value'),
        ));
        $scope = $span->activate();

        try {
            $message = (new TraceDecorator())(Message::create(new ProfileVisited(ProfileId::fromString('1'))));
        } finally {
            $scope->detach();
        }

        self::assertEquals(
            [new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'vendor=value')],
            $message->headers(),
        );
    }
}
