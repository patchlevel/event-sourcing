<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;

/** A tracer provider that keeps the spans in memory, so the tests need no sdk. */
final class RecordingTracerProvider implements TracerProviderInterface
{
    /** @var list<RecordingSpan> */
    public array $spans = [];

    /** @var list<string> */
    public array $tracers = [];

    public function __construct(
        public bool $enabled = true,
    ) {
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function getTracer(
        string $name,
        string|null $version = null,
        string|null $schemaUrl = null,
        iterable $attributes = [],
    ): TracerInterface {
        $this->tracers[] = $name;

        return new RecordingTracer($this);
    }
}
