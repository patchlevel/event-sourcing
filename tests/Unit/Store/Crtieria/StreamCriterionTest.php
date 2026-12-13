<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Store\Crtieria;

use Patchlevel\EventSourcing\Store\Criteria\StreamCriterion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StreamCriterion::class)]
final class StreamCriterionTest extends TestCase
{
    public function testStreamNames(): void
    {
        $criterion = new StreamCriterion('profile-1', 'profile-2');

        self::assertSame(['profile-1', 'profile-2'], $criterion->streamName);
    }

    public function testStreamNamesAreAListWithNamedArguments(): void
    {
        $criterion = new StreamCriterion(...['foo' => 'profile-1', 'bar' => 'profile-2']);

        self::assertSame(['profile-1', 'profile-2'], $criterion->streamName);
    }

    public function testStartWith(): void
    {
        $criterion = StreamCriterion::startWith('profile-');

        self::assertSame(['profile-*'], $criterion->streamName);
    }

    public function testAll(): void
    {
        self::assertTrue((new StreamCriterion('profile-1', '*'))->all());
        self::assertFalse((new StreamCriterion('profile-1', 'profile-*'))->all());
    }
}
