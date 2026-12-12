<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Context\Scope;

final class CausationPropagator implements ContextPropagator
{
    public function __construct(
        private readonly CausationContext $context,
    ) {
    }

    /** @return list<object> */
    public function inject(): array
    {
        $cause = $this->context->current();

        if (!$cause) {
            return [];
        }

        return [$cause->correlationHeader(), $cause->causationHeader()];
    }

    /** @param list<object> $headers */
    public function extract(array $headers): Scope
    {
        $correlation = null;
        $causation = null;

        foreach ($headers as $header) {
            if ($header instanceof CorrelationHeader) {
                $correlation = $header;
            }

            if (!($header instanceof CausationHeader)) {
                continue;
            }

            $causation = $header;
        }

        if (!$correlation || !$causation) {
            return new Scope();
        }

        return $this->context->enter(Cause::fromHeaders($correlation, $causation));
    }
}
