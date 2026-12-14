<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

/** How the span of a subscriber relates to the trace the processed event was recorded in. */
enum TraceParent: string
{
    /** The span continues the trace of the event. */
    case Child = 'child';

    /** The span starts a new trace that links to the trace of the event. */
    case Link = 'link';

    /** No span is created. */
    case None = 'none';
}
