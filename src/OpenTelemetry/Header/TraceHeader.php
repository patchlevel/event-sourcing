<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry\Header;

/**
 * The trace a message was created in, in the format of the W3C trace context.
 *
 * @immutable
 */
final class TraceHeader
{
    public function __construct(
        public readonly string $traceparent,
        public readonly string|null $tracestate = null,
    ) {
    }
}
