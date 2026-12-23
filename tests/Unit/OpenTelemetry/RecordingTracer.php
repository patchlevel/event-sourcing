<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\TracerInterface;

final class RecordingTracer implements TracerInterface
{
    public function __construct(
        private readonly RecordingTracerProvider $provider,
    ) {
    }

    public function spanBuilder(string $spanName): SpanBuilderInterface
    {
        return new RecordingSpanBuilder($this->provider, $spanName);
    }

    public function isEnabled(): bool
    {
        return $this->provider->enabled;
    }
}
