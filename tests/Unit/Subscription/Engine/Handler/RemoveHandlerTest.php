<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine\Handler;

use Closure;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Attribute\Teardown;
use Patchlevel\EventSourcing\Subscription\Cleanup\CleanupFailed;
use Patchlevel\EventSourcing\Subscription\Cleanup\CleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropTableTask;
use Patchlevel\EventSourcing\Subscription\Cleanup\DefaultCleaner;
use Patchlevel\EventSourcing\Subscription\Engine\CleanerNotConfigured;
use Patchlevel\EventSourcing\Subscription\Engine\CleanupRunner;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Remove as RemoveCommand;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnSubscriptionRemoved;
use Patchlevel\EventSourcing\Subscription\Engine\Handler\RemoveHandler;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessor;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(RemoveHandler::class)]
final class RemoveHandlerTest extends TestCase
{
    /** @var list<Subscription> */
    private array $removedSubscriptions = [];

    protected function setUp(): void
    {
        $this->removedSubscriptions = [];
    }

    private function recordingDispatcher(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            OnSubscriptionRemoved::class,
            function (OnSubscriptionRemoved $event): void {
                $this->removedSubscriptions[] = $event->subscription;
            },
        );

        return $dispatcher;
    }

    /** @param list<object> $subscribers */
    private function createHandler(
        DummySubscriptionStore $store,
        array $subscribers = [],
        CleanupRunner|null $cleanupRunner = null,
    ): RemoveHandler {
        $subscriptionManager = new SubscriptionManager($store);

        return new RemoveHandler(
            $subscriptionManager,
            new MetadataSubscriberAccessorRepository($subscribers),
            $cleanupRunner ?? new CleanupRunner($subscriptionManager, null, new NullLogger()),
            $this->recordingDispatcher(),
            new NullLogger(),
        );
    }

    public function testRemoveWithSubscriber(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $dropped = false;

            #[Teardown]
            public function drop(): void
            {
                $this->dropped = true;
            }
        };

        $subscription = new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new RemoveCommand());

        self::assertEquals([], $result->errors);
        $store->assertNoUpdated();
        $store->assertRemoved($subscription);
        self::assertTrue($subscriber->dropped);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testRemoveWithoutDropMethod(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $subscription = new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new RemoveCommand());

        self::assertEquals([], $result->errors);
        $store->assertNoUpdated();
        $store->assertRemoved($subscription);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testRemoveWithSubscriberAndError(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            #[Teardown]
            public function drop(): void
            {
                throw new RuntimeException('ERROR');
            }
        };

        $subscription = new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new RemoveCommand());

        self::assertCount(1, $result->errors);

        $error = $result->errors[0];
        self::assertEquals($subscriptionId, $error->subscriptionId);
        self::assertEquals('ERROR', $error->message);
        self::assertInstanceOf(RuntimeException::class, $error->throwable);

        $store->assertNoUpdated();
        $store->assertRemoved($subscription);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testRemoveNewSubscriber(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $dropped = false;

            #[Teardown]
            public function drop(): void
            {
                $this->dropped = true;
            }
        };

        $subscription = new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new RemoveCommand());

        self::assertEquals([], $result->errors);
        $store->assertNoUpdated();
        $store->assertRemoved($subscription);
        self::assertFalse($subscriber->dropped);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testRemoveWithoutSubscriber(): void
    {
        $subscriberId = 'test';

        $subscription = new Subscription($subscriberId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store);
        $result = $handler(new RemoveCommand());

        self::assertEquals([], $result->errors);
        $store->assertNoUpdated();
        $store->assertRemoved($subscription);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testRemoveWithCleanupAndWithoutCleaner(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $subscription = new Subscription(
            $subscriptionId,
            Subscription::DEFAULT_GROUP,
            RunMode::FromBeginning,
            Status::Detached,
            cleanupTasks: [new DropTableTask('test')],
        );
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);

        $result = $handler(new RemoveCommand());

        self::assertCount(1, $result->errors);
        self::assertSame($subscriptionId, $result->errors[0]->subscriptionId);
        self::assertInstanceOf(CleanerNotConfigured::class, $result->errors[0]->throwable);
    }

    public function testRemoveWithCleanupAndSubscriber(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $task = new DropTableTask('test');
        $subscription = new Subscription(
            $subscriptionId,
            Subscription::DEFAULT_GROUP,
            RunMode::FromBeginning,
            Status::Detached,
            cleanupTasks: [$task],
        );
        $store = new DummySubscriptionStore([$subscription]);

        $cleanupHandler = $this->createMock(CleanupTaskHandler::class);
        $cleanupHandler->expects($this->once())->method('supports')->with($task)->willReturn(true);
        $cleanupHandler->expects($this->once())->method('__invoke')->with($task);

        $subscriptionManager = new SubscriptionManager($store);
        $handler = new RemoveHandler(
            $subscriptionManager,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new CleanupRunner($subscriptionManager, new DefaultCleaner([$cleanupHandler]), new NullLogger()),
            $this->recordingDispatcher(),
            new NullLogger(),
        );

        $result = $handler(new RemoveCommand());

        self::assertEquals([], $result->errors);
        $store->assertNoUpdated();
        $store->assertRemoved($subscription);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testRemoveWithCleanupHandlerError(): void
    {
        $subscriptionId = 'test';

        $task = new DropTableTask('test');
        $subscription = new Subscription(
            $subscriptionId,
            Subscription::DEFAULT_GROUP,
            RunMode::FromBeginning,
            Status::Detached,
            cleanupTasks: [$task],
        );
        $store = new DummySubscriptionStore([$subscription]);

        $cleanupHandler = $this->createMock(CleanupTaskHandler::class);
        $cleanupHandler->expects($this->once())->method('supports')->with($task)->willReturn(true);
        $cleanupHandler->expects($this->once())->method('__invoke')->with($task)->willThrowException(new RuntimeException('ERROR'));

        $subscriptionManager = new SubscriptionManager($store);
        $handler = new RemoveHandler(
            $subscriptionManager,
            new MetadataSubscriberAccessorRepository([]),
            new CleanupRunner($subscriptionManager, new DefaultCleaner([$cleanupHandler]), new NullLogger()),
            $this->recordingDispatcher(),
            new NullLogger(),
        );

        $result = $handler(new RemoveCommand());

        self::assertCount(1, $result->errors);

        $error = $result->errors[0];
        self::assertEquals($subscriptionId, $error->subscriptionId);
        self::assertInstanceOf(CleanupFailed::class, $error->throwable);

        $store->assertRemoved($subscription);
        self::assertSame([$subscription], $this->removedSubscriptions);
    }

    public function testLogging(): void
    {
        $new = new #[Subscriber('new', RunMode::FromBeginning)]
        class {
        };

        $failing = new #[Subscriber('failing', RunMode::FromBeginning)]
        class {
            #[Teardown]
            public function drop(): void
            {
                throw new RuntimeException('ERROR');
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription('new', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New),
            new Subscription('missing', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached),
            new Subscription('failing', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached),
        ]);

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $subscriptionManager = new SubscriptionManager($store);
        $handler = new RemoveHandler(
            $subscriptionManager,
            new MetadataSubscriberAccessorRepository([$new, $failing]),
            new CleanupRunner($subscriptionManager, null, new NullLogger()),
            $this->recordingDispatcher(),
            $logger,
        );

        $result = $handler(new RemoveCommand());

        self::assertCount(1, $result->errors);
        self::assertContains(['info', 'Subscription Engine: Subscription "new" removed.'], $logger->records);
        self::assertContains(
            ['info', 'Subscription Engine: Subscription "missing" removed without a suitable subscriber.'],
            $logger->records,
        );
        self::assertContains(
            [
                'error',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" teardown method could not be executed: ERROR',
            ],
            $logger->records,
        );
        self::assertContains(['info', 'Subscription Engine: Subscription "failing" removed.'], $logger->records);
    }

    public function testWaitsForSubscriptionClaimedByAnotherWorker(): void
    {
        $subscription = new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached);
        $criteria = new SubscriptionCriteria(partitions: false);

        $store = $this->createMock(SubscriptionStore::class);
        $store->expects($this->once())->method('find')->with($criteria)->willReturn([$subscription]);
        $store
            ->expects($this->once())
            ->method('inLock')
            ->with($this->isInstanceOf(Closure::class))
            ->willReturnCallback(static fn (Closure $closure): mixed => $closure());
        $store->expects($this->once())->method('claim')->with(['test'], $criteria, true)->willReturn([]);

        $subscriptionManager = new SubscriptionManager($store);
        $handler = new RemoveHandler(
            $subscriptionManager,
            new MetadataSubscriberAccessorRepository([]),
            new CleanupRunner($subscriptionManager, null, new NullLogger()),
            $this->recordingDispatcher(),
            new NullLogger(),
        );

        $result = $handler(new RemoveCommand());

        self::assertEquals([], $result->errors);
        self::assertSame([], $this->removedSubscriptions);
    }
}
