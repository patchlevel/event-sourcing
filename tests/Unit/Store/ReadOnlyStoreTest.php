<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Store;

use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\ReadOnlyStore;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\StoreIsReadOnly;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

#[CoversClass(ReadOnlyStore::class)]
final class ReadOnlyStoreTest extends TestCase
{
    public function testLoad(): void
    {
        $criteria = new Criteria();

        $stream = new Stream();

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->atLeastOnce())->method('load')->with($criteria, 8, 42, true)->willReturn($stream);

        $store = new ReadOnlyStore($parentStore);
        $result = $store->load($criteria, 8, 42, true);

        self::assertSame($stream, $result);
    }

    public function testCount(): void
    {
        $criteria = new Criteria();

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->atLeastOnce())->method('count')->with($criteria);

        $store = new ReadOnlyStore($parentStore);
        $store->count($criteria);
    }

    public function testSave(): void
    {
        $message = new Message(new class () {
        });

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->never())->method('save')->with($message);

        $store = new ReadOnlyStore($parentStore);
        $this->expectException(StoreIsReadOnly::class);
        $store->save($message);
    }

    public function testTransactional(): void
    {
        $callback = static function (): void {
        };

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->atLeastOnce())->method('transactional')->with($callback);

        $store = new ReadOnlyStore($parentStore);
        $store->transactional($callback);
    }

    public function testStreams(): void
    {
        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->atLeastOnce())->method('streams')->willReturn(['foo', 'bar']);

        $store = new ReadOnlyStore($parentStore);

        self::assertEquals(['foo', 'bar'], $store->streams());
    }

    public function testRemove(): void
    {
        $criteria = new Criteria();

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->never())->method('remove')->with($criteria);

        $store = new ReadOnlyStore($parentStore);
        $this->expectException(StoreIsReadOnly::class);
        $store->remove($criteria);
    }

    public function testArchive(): void
    {
        $criteria = new Criteria();

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->never())->method('archive')->with($criteria);

        $store = new ReadOnlyStore($parentStore);
        $this->expectException(StoreIsReadOnly::class);
        $store->archive($criteria);
    }

    public function testLoadWithDefaults(): void
    {
        $stream = new Stream();

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->once())->method('load')->with(null, null, null, false)->willReturn($stream);

        $store = new ReadOnlyStore($parentStore);

        self::assertSame($stream, $store->load());
    }

    public function testSaveLogsMessage(): void
    {
        $message = new Message(new class () {
        });

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string, mixed[]}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message, $context];
            }
        };

        $parentStore = $this->createMock(Store::class);
        $parentStore->expects($this->never())->method('save');

        $store = new ReadOnlyStore($parentStore, $logger);

        $exception = null;

        try {
            $store->save($message);
        } catch (Throwable $exception) {
        }

        self::assertInstanceOf(StoreIsReadOnly::class, $exception);
        self::assertContains(
            ['info', 'tried to save message in read only store', ['message' => $message]],
            $logger->records,
        );
    }
}
