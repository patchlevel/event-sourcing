<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Fixture;

/** The pgsql driver adds this method to PDO only at runtime, so PDO itself can not be mocked with it. */
interface PgsqlNotifyConnection
{
    /** @return array<array-key, mixed>|false */
    public function pgsqlGetNotify(int $fetchMode, int $timeoutMilliseconds): array|false;
}
