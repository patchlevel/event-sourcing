<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Console\Command;

use Patchlevel\EventSourcing\Console\Command\WatchCommand;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Message\StreamClosed;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\Criteria\FromIndexCriterion;
use Patchlevel\EventSourcing\Store\Criteria\StreamCriterion;
use Patchlevel\EventSourcing\Store\InMemoryStore;
use Patchlevel\EventSourcing\Store\ListenableStore;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

use function file_exists;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function touch;
use function unlink;

#[CoversClass(WatchCommand::class)]
final class WatchCommandTest extends TestCase
{
    public function testSuccessfulWithLogger(): void
    {
        $store = new InMemoryStore();

        $serializer = $this->createMock(EventSerializer::class);

        $headersSerializer = $this->createMock(HeadersSerializer::class);

        $commandTest = new CommandTester(
            new WatchCommand(
                $store,
                $serializer,
                $headersSerializer,
            ),
        );

        $commandTest->execute(
            // inputs
            ['--run-limit' => 1],
            // options
            [
                'verbosity' => OutputInterface::VERBOSITY_DEBUG,
                'capture_stderr_separately' => true,
            ],
        );

        $display = $commandTest->getErrorOutput();
        self::assertStringContainsString('Worker terminated', $display);
    }

    public function testMaxIterationReached(): void
    {
        $store = new InMemoryStore();

        $serializer = $this->createMock(EventSerializer::class);

        $headersSerializer = $this->createMock(HeadersSerializer::class);

        $commandTest = new CommandTester(
            new WatchCommand(
                $store,
                $serializer,
                $headersSerializer,
            ),
        );

        $runLimit = 2;

        $commandTest->execute(
            // inputs
            [
                '--sleep' => 0,
                '--run-limit' => $runLimit,
            ],
            // options
            [
                'verbosity' => OutputInterface::VERBOSITY_DEBUG,
                'capture_stderr_separately' => true,
            ],
        );

        $display = $commandTest->getErrorOutput();
        self::assertStringContainsString(
            sprintf('Worker stopped due to maximum iteration of %d', $runLimit),
            $display,
        );
    }

    public function testStopsOnRestartSignal(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'restart');
        touch($file, time() + 60);

        $commandTest = new CommandTester(
            new WatchCommand(
                new InMemoryStore(),
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $commandTest->execute(
            ['--sleep' => 0, '--restart-signal-file' => $file],
            [
                'verbosity' => OutputInterface::VERBOSITY_DEBUG,
                'capture_stderr_separately' => true,
            ],
        );

        unlink($file);

        self::assertStringContainsString(
            sprintf('Worker stopped due to restart signal from %s', $file),
            $commandTest->getErrorOutput(),
        );
    }

    public function testWithHeartbeat(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'heartbeat');

        $commandTest = new CommandTester(
            new WatchCommand(
                new InMemoryStore(),
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $commandTest->execute(['--run-limit' => 1, '--heartbeat-file' => $file]);

        self::assertFalse(file_exists($file));
    }

    public function testLoadFromCurrentIndex(): void
    {
        $currentStream = new Stream([5 => new Message(new ProfileVisited(ProfileId::fromString('1')))]);
        $stream = new Stream();

        $store = $this->createMock(Store::class);
        $store->expects($this->exactly(2))->method('load')->willReturnCallback(
            static function (
                Criteria|null $criteria = null,
                int|null $limit = null,
                int|null $offset = null,
                bool $backwards = false,
            ) use (
                $currentStream,
                $stream,
            ): Stream {
                if ($backwards) {
                    self::assertNull($criteria);
                    self::assertSame(1, $limit);
                    self::assertNull($offset);

                    return $currentStream;
                }

                self::assertEquals(new Criteria(new FromIndexCriterion(5)), $criteria);
                self::assertNull($limit);
                self::assertNull($offset);

                return $stream;
            },
        );

        $commandTest = new CommandTester(
            new WatchCommand(
                $store,
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $exitCode = $commandTest->execute(['--sleep' => 0, '--run-limit' => 1]);

        self::assertSame(0, $exitCode);

        $this->expectException(StreamClosed::class);
        $currentStream->end();
    }

    public function testLoadFromBeginningAndStreamName(): void
    {
        $stream = new Stream();

        $store = $this->createMock(Store::class);
        $store->expects($this->exactly(2))->method('load')->willReturnCallback(
            static function (
                Criteria|null $criteria = null,
                int|null $limit = null,
                int|null $offset = null,
                bool $backwards = false,
            ) use ($stream): Stream {
                if ($backwards) {
                    self::assertNull($criteria);
                    self::assertSame(1, $limit);
                    self::assertNull($offset);

                    return new Stream();
                }

                self::assertEquals(
                    new Criteria(new StreamCriterion('profile-*'), new FromIndexCriterion(0)),
                    $criteria,
                );
                self::assertNull($limit);
                self::assertNull($offset);

                return $stream;
            },
        );

        $commandTest = new CommandTester(
            new WatchCommand(
                $store,
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $exitCode = $commandTest->execute(['--sleep' => 0, '--run-limit' => 1, '--stream' => 'profile-*']);

        self::assertSame(0, $exitCode);

        $this->expectException(StreamClosed::class);
        $stream->end();
    }

    public function testSleepBetweenRuns(): void
    {
        $commandTest = new CommandTester(
            new WatchCommand(
                new InMemoryStore(),
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $commandTest->execute(
            ['--sleep' => 250, '--run-limit' => 2],
            [
                'verbosity' => OutputInterface::VERBOSITY_DEBUG,
                'capture_stderr_separately' => true,
            ],
        );

        self::assertStringContainsString('Worker sleep for', $commandTest->getErrorOutput());
    }

    public function testWaitOnListenableStore(): void
    {
        $store = $this->createMockForIntersectionOfInterfaces([Store::class, ListenableStore::class]);
        $store->expects($this->exactly(3))->method('load')->willReturnCallback(
            static function (
                Criteria|null $criteria = null,
                int|null $limit = null,
                int|null $offset = null,
                bool $backwards = false,
            ): Stream {
                if ($backwards) {
                    self::assertNull($criteria);
                    self::assertSame(1, $limit);
                    self::assertNull($offset);

                    return new Stream();
                }

                self::assertEquals(new Criteria(new FromIndexCriterion(0)), $criteria);
                self::assertNull($limit);
                self::assertNull($offset);

                return new Stream();
            },
        );
        $store->expects($this->exactly(2))->method('wait')->with(20);

        $commandTest = new CommandTester(
            new WatchCommand(
                $store,
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $commandTest->execute(
            ['--sleep' => 20, '--run-limit' => 2],
            [
                'verbosity' => OutputInterface::VERBOSITY_DEBUG,
                'capture_stderr_separately' => true,
            ],
        );

        self::assertStringNotContainsString('Worker sleep for', $commandTest->getErrorOutput());
    }

    public function testWaitWithDefaultSleep(): void
    {
        $store = $this->createMockForIntersectionOfInterfaces([Store::class, ListenableStore::class]);
        $store->expects($this->exactly(2))->method('load')->willReturnCallback(
            static function (
                Criteria|null $criteria = null,
                int|null $limit = null,
                int|null $offset = null,
                bool $backwards = false,
            ): Stream {
                if ($backwards) {
                    self::assertNull($criteria);
                    self::assertSame(1, $limit);
                    self::assertNull($offset);

                    return new Stream();
                }

                self::assertEquals(new Criteria(new FromIndexCriterion(0)), $criteria);
                self::assertNull($limit);
                self::assertNull($offset);

                return new Stream();
            },
        );
        $store->expects($this->once())->method('wait')->with(1000);

        $commandTest = new CommandTester(
            new WatchCommand(
                $store,
                $this->createMock(EventSerializer::class),
                $this->createMock(HeadersSerializer::class),
            ),
        );

        $exitCode = $commandTest->execute(['--run-limit' => 1]);

        self::assertSame(0, $exitCode);
    }
}
