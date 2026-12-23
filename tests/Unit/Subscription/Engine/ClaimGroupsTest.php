<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use Patchlevel\EventSourcing\Subscription\Engine\ClaimGroups;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClaimGroups::class)]
final class ClaimGroupsTest extends TestCase
{
    public function testInstantiate(): void
    {
        $groups = new ClaimGroups(5, 100, 50);

        self::assertSame(5, $groups->subscriptions);
        self::assertSame(100, $groups->partitions);
        self::assertSame(50, $groups->positionWindow);
    }

    public function testInstantiateWithDefaults(): void
    {
        $groups = new ClaimGroups();

        self::assertSame(1, $groups->subscriptions);
        self::assertSame(1, $groups->partitions);
        self::assertSame(ClaimGroups::DEFAULT_POSITION_WINDOW, $groups->positionWindow);
    }
}
