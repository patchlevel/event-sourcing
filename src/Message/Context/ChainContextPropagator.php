<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Context;

use function array_reverse;
use function array_values;
use function is_array;
use function iterator_to_array;

final class ChainContextPropagator implements ContextPropagator
{
    /** @var list<ContextPropagator> */
    private readonly array $propagators;

    /** @param iterable<ContextPropagator> $propagators */
    public function __construct(iterable $propagators)
    {
        $this->propagators = array_values(
            is_array($propagators) ? $propagators : iterator_to_array($propagators, false),
        );
    }

    /** @return list<object> */
    public function inject(): array
    {
        $headers = [];

        foreach ($this->propagators as $propagator) {
            foreach ($propagator->inject() as $header) {
                $headers[] = $header;
            }
        }

        return $headers;
    }

    /** @param list<object> $headers */
    public function extract(array $headers): Scope
    {
        $scopes = [];

        foreach ($this->propagators as $propagator) {
            $scopes[] = $propagator->extract($headers);
        }

        return new Scope(static function () use ($scopes): void {
            foreach (array_reverse($scopes) as $scope) {
                $scope->close();
            }
        });
    }
}
