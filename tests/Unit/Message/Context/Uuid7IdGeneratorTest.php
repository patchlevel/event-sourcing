<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Message\Context;

use Patchlevel\EventSourcing\Message\Context\Uuid7IdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Uuid7IdGenerator::class)]
final class Uuid7IdGeneratorTest extends TestCase
{
    public function testGeneratesDifferentUuids(): void
    {
        $generator = new Uuid7IdGenerator();

        $first = $generator->generate();
        $second = $generator->generate();

        self::assertNotSame($first, $second);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', $first);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', $second);
    }
}
