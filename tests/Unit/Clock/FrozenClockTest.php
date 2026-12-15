<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Clock;

use DateTimeImmutable;
use Patchlevel\EventSourcing\Clock\FrozenClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FrozenClock::class)]
final class FrozenClockTest extends TestCase
{
    public function testCreateDateTimeImmutableWithFrozenClock(): void
    {
        $current = new DateTimeImmutable('2020-01-01 22:00:00');
        $clock = new FrozenClock($current);

        $new = $clock->now();

        self::assertEquals($current, $new);
        self::assertNotSame($current, $new);
    }

    public function testSleep(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2020-01-01 22:00:00'));
        $clock->sleep(1);

        self::assertEquals(new DateTimeImmutable('2020-01-01 22:00:01'), $clock->now());
    }

    public function testReFreeze(): void
    {
        $date1 = new DateTimeImmutable('2020-01-01 22:00:00');
        $clock = new FrozenClock($date1);
        $new1 = $clock->now();

        $date2 = new DateTimeImmutable('2020-01-02 10:30:00');
        $clock->update($date2);
        $new2 = $clock->now();

        self::assertEquals($date1, $new1);
        self::assertEquals($date2, $new2);
        self::assertNotEquals($new1, $new2);
    }
}
