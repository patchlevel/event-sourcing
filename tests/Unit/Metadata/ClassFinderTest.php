<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Metadata;

use Patchlevel\EventSourcing\Metadata\ClassFinder;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function count;
use function sort;

#[CoversClass(ClassFinder::class)]
final class ClassFinderTest extends TestCase
{
    public function testEmpty(): void
    {
        $finder = new ClassFinder();
        $classes = $finder->findClassNames([__DIR__ . '/../../../docs']);

        self::assertCount(0, $classes);
    }

    public function testNoPaths(): void
    {
        $finder = new ClassFinder();
        $classes = $finder->findClassNames([]);

        self::assertCount(0, $classes);
    }

    public function testLoadDirectory(): void
    {
        $finder = new ClassFinder();
        $classes = $finder->findClassNames([__DIR__ . '/../Fixture']);

        self::assertContains(Profile::class, $classes);
    }

    public function testClassNamesAreSorted(): void
    {
        $finder = new ClassFinder();
        $classes = $finder->findClassNames([__DIR__ . '/../Fixture']);

        $sorted = $classes;
        sort($sorted);

        self::assertGreaterThan(1, count($classes));
        self::assertSame($sorted, $classes);
    }
}
