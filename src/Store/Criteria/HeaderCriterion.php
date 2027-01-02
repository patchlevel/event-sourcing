<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Store\Criteria;

/**
 * Matches messages whose stored custom headers contain the given subset.
 * The headers are indexed by their registered header name,
 * an empty subset only checks that the header exists.
 *
 * @experimental
 */
final class HeaderCriterion
{
    /** @param array<string, array<string, mixed>> $headers */
    public function __construct(
        public readonly array $headers,
    ) {
    }
}
