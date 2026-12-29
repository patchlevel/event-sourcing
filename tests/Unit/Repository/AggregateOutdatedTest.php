<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Repository;

use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(AggregateOutdated::class)]
final class AggregateOutdatedTest extends TestCase
{
    public function testCreate(): void
    {
        $previous = new RuntimeException();
        $exception = new AggregateOutdated(Profile::class, ProfileId::fromString('1'), $previous);

        self::assertSame(
            'Aggregate Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile with id 1 is outdated. There are new events in the store. Please reload the aggregate.',
            $exception->getMessage(),
        );
        self::assertSame(0, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
    }
}
