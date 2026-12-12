<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use Closure;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Throwable;

/** @internal */
final class Instrumentation
{
    public const NAME = 'patchlevel/event-sourcing';

    private TracerProviderInterface|null $provider = null;
    private TracerInterface|null $tracer = null;

    public function __construct(
        private readonly TracerProviderInterface|null $tracerProvider = null,
    ) {
    }

    /**
     * The global tracer provider is asked on every call, an application may register its sdk late.
     * The tracer itself is kept as long as the provider stays the same.
     */
    public function tracer(): TracerInterface
    {
        $provider = $this->tracerProvider ?? Globals::tracerProvider();

        if ($this->tracer === null || $this->provider !== $provider) {
            $this->provider = $provider;
            $this->tracer = $provider->getTracer(self::NAME);
        }

        return $this->tracer;
    }

    /**
     * The span is the active one while the callback runs. An exception is recorded and passes through.
     * An expected exception is no error, it only adds an event with the given name to the span.
     *
     * @param Closure(): T                           $callback
     * @param array<class-string<Throwable>, string> $expected
     *
     * @return T
     *
     * @template T
     */
    public static function run(SpanBuilderInterface $builder, Closure $callback, array $expected = []): mixed
    {
        $span = $builder->startSpan();
        $scope = $span->activate();

        try {
            return $callback();
        } catch (Throwable $throwable) {
            foreach ($expected as $class => $name) {
                if ($throwable instanceof $class) {
                    $span->addEvent($name);

                    throw $throwable;
                }
            }

            $span->recordException($throwable);
            $span->setStatus(StatusCode::STATUS_ERROR, $throwable->getMessage());

            throw $throwable;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
