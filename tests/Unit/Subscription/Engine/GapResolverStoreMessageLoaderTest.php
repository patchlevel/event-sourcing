<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use DateTimeImmutable;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Message\StreamClosed;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\Criteria\FromIndexCriterion;
use Patchlevel\EventSourcing\Store\Criteria\IndexCriterion;
use Patchlevel\EventSourcing\Store\Header\RecordedOnHeader;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use stdClass;

final class GapResolverStoreMessageLoaderTest extends TestCase
{
    public function testEmpty(): void
    {
        $store = $this->createMock(Store::class);
        $store->method('load')->with(new Criteria(new FromIndexCriterion(0)))->willReturn(new Stream([]));

        $loader = new GapResolverStoreMessageLoader($store);

        $stream = $loader->load(0, []);

        $this->assertEqualsStream([], $stream);
    }

    public function testNoGap(): void
    {
        $store = $this->createMock(Store::class);

        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(new FromIndexCriterion(0)))
            ->willReturn(new Stream([
                1 => new Message(new stdClass()),
                2 => new Message(new stdClass()),
                3 => new Message(new stdClass()),
                4 => new Message(new stdClass()),
            ]));

        $loader = new GapResolverStoreMessageLoader($store);

        $stream = $loader->load(0, []);

        $this->assertEqualsStream([
            1 => new Message(new stdClass()),
            2 => new Message(new stdClass()),
            3 => new Message(new stdClass()),
            4 => new Message(new stdClass()),
        ], $stream);
    }

    public function testNoGapFromHigherIndex(): void
    {
        $store = $this->createMock(Store::class);

        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(new FromIndexCriterion(5)))
            ->willReturn(new Stream([
                6 => new Message(new stdClass()),
                7 => new Message(new stdClass()),
                8 => new Message(new stdClass()),
                9 => new Message(new stdClass()),
            ]));

        $loader = new GapResolverStoreMessageLoader($store);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream(
            [
                6 => new Message(new stdClass()),
                7 => new Message(new stdClass()),
                8 => new Message(new stdClass()),
                9 => new Message(new stdClass()),
            ],
            $stream,
        );
    }

    public function testWithGapAndFill(): void
    {
        $store = $this->createMock(Store::class);

        $store
            ->expects($this->exactly(2))
            ->method('load')
            ->willReturnCallback(
                static fn (Criteria $criteria) => match ($criteria->get(FromIndexCriterion::class)->fromIndex) {
                    5 => new Stream([
                        6 => new Message(new stdClass()),
                        7 => new Message(new stdClass()),
                        9 => new Message(new stdClass()),
                    ]),
                    7 => new Stream([
                        8 => new Message(new stdClass()),
                        9 => new Message(new stdClass()),
                    ]),
                    default => new RuntimeException('Unmatched case!')
                },
            );

        $loader = new GapResolverStoreMessageLoader($store);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream([
            6 => new Message(new stdClass()),
            7 => new Message(new stdClass()),
            8 => new Message(new stdClass()),
            9 => new Message(new stdClass()),
        ], $stream);
    }

    public function testWithGapWithoutFill(): void
    {
        $store = $this->createMock(Store::class);

        $store
            ->expects($this->exactly(5))
            ->method('load')
            ->willReturnCallback(static fn (Criteria $criteria) => match ($criteria->get(FromIndexCriterion::class)->fromIndex) {
                5 => new Stream([
                    6 => new Message(new stdClass()),
                    7 => new Message(new stdClass()),
                    9 => new Message(new stdClass()),
                ]),
                7 => new Stream([
                    9 => new Message(new stdClass()),
                ]),
                default => new RuntimeException('Unmatched case!')
            });

        $loader = new GapResolverStoreMessageLoader($store);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream([
            6 => new Message(new stdClass()),
            7 => new Message(new stdClass()),
            9 => new Message(new stdClass()),
        ], $stream);
    }

    public function testGapAndInDetectionWindowForRecordedOnHeader(): void
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock
            ->expects($this->exactly(5))
            ->method('now')
            ->willReturn(new DateTimeImmutable('2023-10-01 00:00:03'));

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(5))
            ->method('load')
            ->willReturnCallback(fn (Criteria $criteria) => match ($criteria->get(FromIndexCriterion::class)->fromIndex) {
                5 => new Stream([
                    6 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:00')),
                    7 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:01')),
                    9 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:02')),
                ]),
                7 => new Stream([
                    9 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:02')),
                ]),
                default => new RuntimeException('Unmatched case!')
            });

        $loader = new GapResolverStoreMessageLoader($store, $clock);
        $stream = $loader->load(5, []);

        $this->assertEqualsStream(
            [
                6 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:00')),
                7 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:01')),
                9 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:02')),
            ],
            $stream,
        );
    }

    public function testGapAndNotInDetectionWindowForRecordedOnHeader(): void
    {
        $store = $this->createMock(Store::class);
        $clock = $this->createMock(ClockInterface::class);

        $clock->expects($this->exactly(1))->method('now')->willReturn(new DateTimeImmutable('2023-12-01 00:00:00'));

        $store->expects($this->once())->method('load')->with(new Criteria(new FromIndexCriterion(5)))->willReturn(new Stream([
            6 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:00')),
            7 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:01')),
            9 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:02')),
        ]));

        $loader = new GapResolverStoreMessageLoader($store, $clock);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream([
            6 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:00')),
            7 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:01')),
            9 => $this->createMessageWithRecordedOn(new DateTimeImmutable('2023-10-01 00:00:02')),
        ], $stream);
    }

    private function createMessageWithRecordedOn(DateTimeImmutable $dateTime): Message
    {
        return (new Message(new stdClass()))
            ->withHeader(new RecordedOnHeader($dateTime));
    }

    /** @param array<int, Message> $expected */
    private function assertEqualsStream(array $expected, Stream $actual): void
    {
        $result = [];

        foreach ($actual as $message) {
            $index = $actual->index();
            self::assertNotNull($index);

            $result[$index] = $message;
        }

        self::assertEquals($expected, $result);
    }

    public function testLoadIndices(): void
    {
        $stream = new Stream();

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(new IndexCriterion(3, 7)))
            ->willReturn($stream);

        $loader = new GapResolverStoreMessageLoader($store);

        self::assertSame($stream, $loader->loadIndices([3, 7]));
    }

    public function testGapOnFirstMessageUsesAllRetries(): void
    {
        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(3))
            ->method('load')
            ->with(new Criteria(new FromIndexCriterion(5)))
            ->willReturnCallback(static fn (): Stream => new Stream([7 => new Message(new stdClass())]));

        $loader = new GapResolverStoreMessageLoader($store, retriesInMs: [0, 0]);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream([7 => new Message(new stdClass())], $stream);
    }

    public function testStreamWithGapIsClosedBeforeRetry(): void
    {
        /** @var list<Stream> $streams */
        $streams = [];
        $closedBeforeRetry = [];

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->exactly(2))
            ->method('load')
            ->with(new Criteria(new FromIndexCriterion(5)))
            ->willReturnCallback(static function () use (&$streams, &$closedBeforeRetry): Stream {
                foreach ($streams as $previous) {
                    try {
                        $previous->valid();
                        $closedBeforeRetry[] = false;
                    } catch (StreamClosed) {
                        $closedBeforeRetry[] = true;
                    }
                }

                $stream = new Stream([7 => new Message(new stdClass())]);
                $streams[] = $stream;

                return $stream;
            });

        $loader = new GapResolverStoreMessageLoader($store, retriesInMs: [0]);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream([7 => new Message(new stdClass())], $stream);
        self::assertSame([true], $closedBeforeRetry);
    }

    public function testStreamIsClosedAfterLoading(): void
    {
        $inner = new Stream([1 => new Message(new stdClass())]);

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(new FromIndexCriterion(0)))
            ->willReturn($inner);

        $loader = new GapResolverStoreMessageLoader($store);

        $stream = $loader->load(0, []);

        $this->assertEqualsStream([1 => new Message(new stdClass())], $stream);

        $this->expectException(StreamClosed::class);

        $inner->valid();
    }

    public function testMessageRecordedExactlyAtTheStartOfTheDetectionWindowIsNotRetried(): void
    {
        $clock = $this->createMock(ClockInterface::class);
        $clock
            ->expects($this->once())
            ->method('now')
            ->with()
            ->willReturn(new DateTimeImmutable('2023-10-01 00:05:00'));

        $message = (new Message(new stdClass()))
            ->withHeader(new RecordedOnHeader(new DateTimeImmutable('2023-10-01 00:00:00')));

        $store = $this->createMock(Store::class);
        $store
            ->expects($this->once())
            ->method('load')
            ->with(new Criteria(new FromIndexCriterion(5)))
            ->willReturn(new Stream([7 => $message]));

        $loader = new GapResolverStoreMessageLoader($store, $clock, [0]);

        $stream = $loader->load(5, []);

        $this->assertEqualsStream([7 => $message], $stream);
    }
}
