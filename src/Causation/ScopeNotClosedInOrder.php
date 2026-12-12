<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use RuntimeException;

use function sprintf;

final class ScopeNotClosedInOrder extends RuntimeException
{
    public function __construct(Cause $cause)
    {
        parent::__construct(sprintf(
            'The scope of the cause "%s" (%s) is closed, but a cause that was entered after it is still open.',
            $cause->id,
            $cause->type->value,
        ));
    }
}
