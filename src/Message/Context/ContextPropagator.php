<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Context;

/**
 * Carries the current context over a boundary: onto the events that are recorded, and into a queue or an outbox.
 * The carrier is a list of headers, so it can be serialized with the headers serializer.
 */
interface ContextPropagator
{
    /** @return list<object> the headers that describe the current context */
    public function inject(): array;

    /**
     * Enters the transported context on the receiving side, until the scope is closed.
     *
     * @param list<object> $headers
     */
    public function extract(array $headers): Scope;
}
