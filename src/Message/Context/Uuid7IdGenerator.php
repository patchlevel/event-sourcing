<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Context;

use Ramsey\Uuid\Uuid;

final class Uuid7IdGenerator implements IdGenerator
{
    public function generate(): string
    {
        return Uuid::uuid7()->toString();
    }
}
