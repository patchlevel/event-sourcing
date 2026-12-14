<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Store\Criteria;

/**
 * Matches events whose stored payload contains the given subset.
 *
 * @experimental
 */
final class PayloadCriterion
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly array $payload,
    ) {
    }
}
