<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use LogicException;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use Patchlevel\EventSourcing\OpenTelemetry\Instrumentation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(Instrumentation::class)]
final class InstrumentationTest extends TestCase
{
    public function testTracerOfTheGivenProvider(): void
    {
        $provider = new RecordingTracerProvider();

        $tracer = (new Instrumentation($provider))->tracer();

        self::assertTrue($tracer->isEnabled());
        self::assertSame(['patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testTheTracerIsKeptForTheProvider(): void
    {
        $provider = new RecordingTracerProvider();
        $instrumentation = new Instrumentation($provider);

        self::assertSame($instrumentation->tracer(), $instrumentation->tracer());
        self::assertSame(['patchlevel/event-sourcing'], $provider->tracers);
    }

    public function testANewGlobalProviderGivesANewTracer(): void
    {
        $instrumentation = new Instrumentation();
        $before = $instrumentation->tracer();

        $provider = new RecordingTracerProvider();
        $scope = Configurator::createNoop()->withTracerProvider($provider)->activate();

        try {
            $tracer = $instrumentation->tracer();
            $again = $instrumentation->tracer();
        } finally {
            $scope->detach();
        }

        self::assertFalse($before->isEnabled());
        self::assertTrue($tracer->isEnabled());
        self::assertSame($tracer, $again);
        self::assertSame(['patchlevel/event-sourcing'], $provider->tracers);
        self::assertFalse($instrumentation->tracer()->isEnabled());
    }

    public function testTracerOfTheGlobalProviderByDefault(): void
    {
        self::assertFalse((new Instrumentation())->tracer()->isEnabled());
    }

    public function testTheSpanIsActiveWhileTheCallbackRuns(): void
    {
        $provider = new RecordingTracerProvider();
        $builder = $provider->getTracer('test')->spanBuilder('test');

        $result = Instrumentation::run($builder, static fn (): string => Span::getCurrent()->getContext()->getSpanId());

        self::assertSame('0000000000000001', $result);
        self::assertCount(1, $provider->spans);
        self::assertTrue($provider->spans[0]->ended);
        self::assertNull($provider->spans[0]->status);
        self::assertSame([], $provider->spans[0]->exceptions);
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    public function testAnExceptionIsRecordedAndPassesThrough(): void
    {
        $provider = new RecordingTracerProvider();
        $builder = $provider->getTracer('test')->spanBuilder('test');
        $error = new RuntimeException('something failed');

        try {
            Instrumentation::run($builder, static function () use ($provider, $error): void {
                if ($provider->enabled) {
                    throw $error;
                }
            });
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertTrue($provider->spans[0]->ended);
        self::assertSame(StatusCode::STATUS_ERROR, $provider->spans[0]->status);
        self::assertSame('something failed', $provider->spans[0]->statusDescription);
        self::assertSame([$error], $provider->spans[0]->exceptions);
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
    }

    public function testAnExpectedExceptionIsAnEventAndNoError(): void
    {
        $provider = new RecordingTracerProvider();
        $builder = $provider->getTracer('test')->spanBuilder('test');
        $error = new RuntimeException('something failed');

        try {
            Instrumentation::run(
                $builder,
                static function () use ($provider, $error): void {
                    if ($provider->enabled) {
                        throw $error;
                    }
                },
                [LogicException::class => 'logic', RuntimeException::class => 'expected'],
            );
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $provider->spans);
        self::assertSame(['expected'], $provider->spans[0]->events);
        self::assertNull($provider->spans[0]->status);
        self::assertSame([], $provider->spans[0]->exceptions);
        self::assertTrue($provider->spans[0]->ended);
        self::assertFalse(Span::getCurrent()->getContext()->isValid());
    }
}
