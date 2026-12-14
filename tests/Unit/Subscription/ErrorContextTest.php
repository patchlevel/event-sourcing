<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription;

use Patchlevel\EventSourcing\Identifier\CustomId;
use Patchlevel\EventSourcing\Subscription\ThrowableToErrorContextTransformer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_fill;
use function count;
use function fclose;
use function fopen;
use function str_repeat;

final class ErrorContextTest extends TestCase
{
    public function testErrorContext(): void
    {
        $resource = fopen('php://memory', 'r');
        self::assertNotFalse($resource);

        $result = ThrowableToErrorContextTransformer::transform(
            $this->createException(
                'test',
                new CustomId('test'),
                $resource,
                ['test' => [1, 2, 3]],
                static fn () => null,
            ),
        );
        fclose($resource);

        self::assertCount(1, $result);
        $error = $result[0];

        self::assertSame(RuntimeException::class, $error['class']);
        self::assertSame('test', $error['message']);
        self::assertSame(0, $error['code']);
        self::assertSame(__FILE__, $error['file']);
        self::assertGreaterThan(0, count($error['trace']));
        self::assertArrayHasKey(0, $error['trace']);

        $firstTrace = $error['trace'][0];

        self::assertArrayHasKey('file', $firstTrace);
        self::assertSame(__FILE__, $firstTrace['file'] ?? null);
        self::assertArrayHasKey('line', $firstTrace);
        self::assertSame('createException', $firstTrace['function'] ?? null);
        self::assertArrayHasKey('class', $firstTrace);
        self::assertSame(self::class, $firstTrace['class'] ?? null);
        self::assertArrayHasKey('type', $firstTrace);
        self::assertSame('->', $firstTrace['type'] ?? null);
        self::assertArrayHasKey('args', $firstTrace);
        self::assertSame([
            ['string', 'test'],
            ['object', 'Patchlevel\EventSourcing\Identifier\CustomId'],
            ['resource', 'stream'],
            [
                'array',
                [
                    'test' => [
                        'array',
                        [
                            ['integer', 1],
                            ['integer', 2],
                            ['integer', 3],
                        ],
                    ],
                ],
            ],
            ['object', 'Closure'],
        ], $firstTrace['args'] ?? null);
    }

    public function testStringWithMaxLengthIsNotTruncated(): void
    {
        $create = static fn (string ...$args): RuntimeException => new RuntimeException('test');

        $result = ThrowableToErrorContextTransformer::transform(
            $create(str_repeat('a', 1000), str_repeat('ä', 1000)),
        );

        self::assertSame(
            [
                ['string', str_repeat('a', 1000)],
                ['string', str_repeat('ä', 1000)],
            ],
            $result[0]['trace'][0]['args'] ?? null,
        );
    }

    public function testTooLongStringIsTruncated(): void
    {
        $create = static fn (string ...$args): RuntimeException => new RuntimeException('test');

        $result = ThrowableToErrorContextTransformer::transform(
            $create('b' . str_repeat('a', 1000), 'ö' . str_repeat('ä', 1000)),
        );

        self::assertSame(
            [
                ['string', '*TOO LONG STRING TRUNCATED* b' . str_repeat('a', 999) . '...'],
                ['string', '*TOO LONG STRING TRUNCATED* ö' . str_repeat('ä', 999) . '...'],
            ],
            $result[0]['trace'][0]['args'] ?? null,
        );
    }

    public function testDeepNestedArrayIsCutOff(): void
    {
        $create = static fn (mixed ...$args): RuntimeException => new RuntimeException('test');

        $argument = ['deep'];
        $expected = ['array', '*DEEP NESTED ARRAY*'];

        for ($i = 0; $i < 11; $i++) {
            $argument = [$argument];
            $expected = ['array', [$expected]];
        }

        $result = ThrowableToErrorContextTransformer::transform($create($argument));

        self::assertSame([$expected], $result[0]['trace'][0]['args'] ?? null);
    }

    public function testMaxEntriesAreNotSkipped(): void
    {
        $create = static fn (int ...$args): RuntimeException => new RuntimeException('test');

        $result = ThrowableToErrorContextTransformer::transform($create(...array_fill(0, 10_000, 1)));

        self::assertSame(array_fill(0, 10_000, ['integer', 1]), $result[0]['trace'][0]['args'] ?? null);
    }

    public function testTooManyEntriesAreSkipped(): void
    {
        $create = static fn (int ...$args): RuntimeException => new RuntimeException('test');

        $result = ThrowableToErrorContextTransformer::transform($create(...array_fill(0, 10_001, 1)));

        self::assertSame(['array', '*SKIPPED over 10000 entries*'], $result[0]['trace'][0]['args'] ?? null);
    }

    public function testNestedEntriesAreCounted(): void
    {
        $create = static fn (mixed ...$args): RuntimeException => new RuntimeException('test');

        $result = ThrowableToErrorContextTransformer::transform($create(array_fill(0, 9_998, 1), 'foo'));

        self::assertSame(
            [
                ['array', array_fill(0, 9_998, ['integer', 1])],
                ['string', 'foo'],
            ],
            $result[0]['trace'][0]['args'] ?? null,
        );
    }

    public function testTooManyNestedEntriesAreSkipped(): void
    {
        $create = static fn (mixed ...$args): RuntimeException => new RuntimeException('test');

        $result = ThrowableToErrorContextTransformer::transform($create(array_fill(0, 10_000, 1)));

        self::assertSame(
            [
                ['array', ['array', '*SKIPPED over 10000 entries*']],
            ],
            $result[0]['trace'][0]['args'] ?? null,
        );
    }

    /**
     * @param resource                $resource
     * @param array<array-key, mixed> $array
     */
    private function createException(
        string $message,
        CustomId $id,
        $resource,
        array $array,
        callable $callable,
    ): RuntimeException {
        return new RuntimeException($message);
    }
}
