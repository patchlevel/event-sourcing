<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Message\Context;

use ArrayObject;
use Generator;
use Patchlevel\EventSourcing\Message\Context\ChainContextPropagator;
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Context\Scope;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChainContextPropagator::class)]
final class ChainContextPropagatorTest extends TestCase
{
    public function testInjectsTheHeadersOfAllPropagators(): void
    {
        $eventId = new EventIdHeader('e1');
        $streamName = new StreamNameHeader('stream');
        $otherStreamName = new StreamNameHeader('other');

        $first = $this->createMock(ContextPropagator::class);
        $first->expects($this->once())->method('inject')->with()->willReturn([$eventId, $streamName]);

        $second = $this->createMock(ContextPropagator::class);
        $second->expects($this->once())->method('inject')->with()->willReturn([]);

        $third = $this->createMock(ContextPropagator::class);
        $third->expects($this->once())->method('inject')->with()->willReturn([$otherStreamName]);

        $propagator = new ChainContextPropagator([$first, 'second' => $second, $third]);

        self::assertSame([$eventId, $streamName, $otherStreamName], $propagator->inject());
    }

    public function testExtractsWithAllPropagatorsAndClosesTheirScopesInReverseOrder(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();
        $headers = [new EventIdHeader('e1')];

        $first = $this->createMock(ContextPropagator::class);
        $first->expects($this->once())->method('extract')->with($headers)->willReturnCallback(
            static function () use ($log): Scope {
                $log[] = 'extract first';

                return new Scope(static function () use ($log): void {
                    $log[] = 'close first';
                });
            },
        );

        $second = $this->createMock(ContextPropagator::class);
        $second->expects($this->once())->method('extract')->with($headers)->willReturnCallback(
            static function () use ($log): Scope {
                $log[] = 'extract second';

                return new Scope(static function () use ($log): void {
                    $log[] = 'close second';
                });
            },
        );

        $propagator = new ChainContextPropagator([$first, $second]);
        $scope = $propagator->extract($headers);

        self::assertSame(['extract first', 'extract second'], $log->getArrayCopy());

        $scope->close();

        self::assertSame(
            ['extract first', 'extract second', 'close second', 'close first'],
            $log->getArrayCopy(),
        );
    }

    public function testPropagatorsOfAnIteratorWithDuplicateKeysAreAllUsed(): void
    {
        $eventId = new EventIdHeader('e1');
        $streamName = new StreamNameHeader('stream');

        $first = $this->createMock(ContextPropagator::class);
        $first->expects($this->once())->method('inject')->with()->willReturn([$eventId]);

        $second = $this->createMock(ContextPropagator::class);
        $second->expects($this->once())->method('inject')->with()->willReturn([$streamName]);

        $propagators = (static function () use ($first, $second): Generator {
            yield from [$first];
            yield from [$second];
        })();

        $propagator = new ChainContextPropagator($propagators);

        self::assertSame([$eventId, $streamName], $propagator->inject());
    }
}
