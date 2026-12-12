<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceState;
use OpenTelemetry\Context\Context;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;
use Patchlevel\EventSourcing\OpenTelemetry\TracePropagator;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TracePropagator::class)]
#[CoversClass(TraceHeader::class)]
final class TracePropagatorTest extends TestCase
{
    public function testInjectsNothingWithoutAnActiveSpan(): void
    {
        self::assertSame([], (new TracePropagator())->inject());
    }

    public function testInjectsTheActiveSpan(): void
    {
        $provider = new RecordingTracerProvider();
        $span = $provider->getTracer('test')->spanBuilder('test')->startSpan();
        $scope = $span->activate();

        try {
            $headers = (new TracePropagator())->inject();
        } finally {
            $scope->detach();
        }

        self::assertEquals(
            [new TraceHeader('00-00000000000000000000000000000001-0000000000000001-01')],
            $headers,
        );
    }

    public function testInjectsTheTraceState(): void
    {
        $span = Span::wrap(SpanContext::create(
            '0af7651916cd43dd8448eb211c80319c',
            'b7ad6b7169203331',
            1,
            new TraceState('vendor=value'),
        ));
        $scope = $span->activate();

        try {
            $headers = (new TracePropagator())->inject();
        } finally {
            $scope->detach();
        }

        self::assertEquals(
            [new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'vendor=value')],
            $headers,
        );
    }

    public function testExtractActivatesTheTransportedTrace(): void
    {
        $propagator = new TracePropagator();

        $scope = $propagator->extract([
            new EventIdHeader('e1'),
            new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'vendor=value'),
        ]);

        $context = Span::getCurrent()->getContext();
        $headers = $propagator->inject();

        $scope->close();

        self::assertSame('0af7651916cd43dd8448eb211c80319c', $context->getTraceId());
        self::assertSame('b7ad6b7169203331', $context->getSpanId());
        self::assertTrue($context->isRemote());
        self::assertTrue($context->isSampled());
        self::assertEquals(
            [new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01', 'vendor=value')],
            $headers,
        );
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    public function testExtractKeepsTheCurrentContext(): void
    {
        $key = Context::createKey('test');
        $outer = Context::getCurrent()->with($key, 'value')->activate();

        $scope = (new TracePropagator())->extract([
            new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'),
        ]);

        $value = Context::getCurrent()->get($key);
        $traceId = Span::getCurrent()->getContext()->getTraceId();

        $scope->close();
        $outer->detach();

        self::assertSame('value', $value);
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $traceId);
    }

    public function testExtractWithoutATraceDoesNothing(): void
    {
        $scope = (new TracePropagator())->extract([new EventIdHeader('e1')]);

        $valid = Span::getCurrent()->getContext()->isValid();

        $scope->close();

        self::assertFalse($valid);
    }

    public function testAnUnsampledTraceStaysUnsampled(): void
    {
        $context = TracePropagator::context(
            new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-00'),
            Context::getRoot(),
        );

        self::assertTrue(Span::fromContext($context)->getContext()->isValid());
        self::assertFalse(Span::fromContext($context)->getContext()->isSampled());
    }

    public function testAnInvalidHeaderGivesTheContextItself(): void
    {
        $root = Context::getRoot();

        self::assertSame($root, TracePropagator::context(new TraceHeader('invalid'), $root));
    }
}
