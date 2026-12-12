<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Message\Context;

use ArrayObject;
use Patchlevel\EventSourcing\Message\Context\Scope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function count;

#[CoversClass(Scope::class)]
final class ScopeTest extends TestCase
{
    public function testCloseCallsTheCallbackOnce(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();

        $scope = new Scope(static function () use ($log): void {
            $log[] = 'closed';
        });

        self::assertSame([], $log->getArrayCopy());

        $scope->close();
        $scope->close();

        self::assertSame(['closed'], $log->getArrayCopy());
    }

    public function testAScopeThatCouldNotBeClosedCanBeClosedAgain(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();

        $scope = new Scope(static function () use ($log): void {
            $log[] = 'close';

            if (count($log) === 1) {
                throw new RuntimeException('not yet');
            }
        });

        try {
            $scope->close();
            self::fail('exception expected');
        } catch (RuntimeException $exception) {
            self::assertSame('not yet', $exception->getMessage());
        }

        $scope->close();
        $scope->close();

        self::assertSame(['close', 'close'], $log->getArrayCopy());
    }

    #[DoesNotPerformAssertions]
    public function testCloseWithoutACallback(): void
    {
        (new Scope())->close();
    }
}
