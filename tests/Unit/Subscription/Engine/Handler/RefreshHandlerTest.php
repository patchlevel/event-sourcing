<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine\Handler;

use Closure;
use Patchlevel\EventSourcing\Attribute\Cleanup;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropTableTask;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Refresh as RefreshCommand;
use Patchlevel\EventSourcing\Subscription\Engine\Handler\RefreshHandler;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;

#[CoversClass(RefreshHandler::class)]
final class RefreshHandlerTest extends TestCase
{
    /** @param list<object> $subscribers */
    private function createHandler(DummySubscriptionStore $store, array $subscribers = []): RefreshHandler
    {
        return new RefreshHandler(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository($subscribers),
            new NullLogger(),
        );
    }

    public function testRefreshSubscriptionsNoChanges(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning, group: 'default')]
        class {
        };

        $subscription = new Subscription('test', 'default', RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $handler(new RefreshCommand());

        $store->assertNoChanges();
        self::assertSame([], $store->claimedIds);
    }

    public function testRefreshSubscriptionsChangeRunMode(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromNow)]
        class {
        };

        $subscription = new Subscription('test', 'default', RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $handler(new RefreshCommand());

        $store->assertUpdated(
            new Subscription('test', 'default', RunMode::FromNow, Status::Active),
        );
    }

    public function testRefreshSubscriptionsChangeGroup(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning, group: 'new-group')]
        class {
        };

        $subscription = new Subscription('test', 'default', RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $handler(new RefreshCommand());

        $store->assertUpdated(
            new Subscription('test', 'new-group', RunMode::FromBeginning, Status::Active),
        );
    }

    public function testRefreshSubscriptionsChangeCleanupTasks(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            /** @return iterable<object> */
            #[Cleanup]
            public function cleanup(): iterable
            {
                yield new DropTableTask('test');
            }
        };

        $subscription = new Subscription('test', 'default', RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $handler(new RefreshCommand());

        $store->assertUpdated(
            new Subscription('test', 'default', RunMode::FromBeginning, Status::Active, cleanupTasks: [new DropTableTask('test')]),
        );
    }

    public function testRefreshSubscriptionsMultipleChanges(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromNow, group: 'new-group')]
        class {
            /** @return iterable<object> */
            #[Cleanup]
            public function cleanup(): iterable
            {
                yield new DropTableTask('test');
            }
        };

        $subscription = new Subscription('test', 'default', RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $handler = $this->createHandler($store, [$subscriber]);
        $handler(new RefreshCommand());

        $store->assertUpdated(
            new Subscription('test', 'new-group', RunMode::FromNow, Status::Active, cleanupTasks: [new DropTableTask('test')]),
        );
    }

    public function testRefreshWithMissingSubscriber(): void
    {
        $subscriptionId = 'test';

        $store = new DummySubscriptionStore([new Subscription($subscriptionId)]);

        $handler = $this->createHandler($store);
        $result = $handler(new RefreshCommand());

        self::assertEquals([], $result->errors);
        self::assertSame([], $store->updatedSubscriptions);
        self::assertSame([], $store->claimedIds);
    }

    public function testLogging(): void
    {
        $allChanged = new #[Subscriber('all_changed', RunMode::FromNow, group: 'new-group')]
        class {
            /** @return iterable<object> */
            #[Cleanup]
            public function cleanup(): iterable
            {
                yield new DropTableTask('test');
            }
        };

        $runModeChanged = new #[Subscriber('run_mode_changed', RunMode::FromNow)]
        class {
        };

        $store = new DummySubscriptionStore([
            new Subscription('all_changed', 'default', RunMode::FromBeginning, Status::Active),
            new Subscription('run_mode_changed', 'default', RunMode::FromBeginning, Status::Active),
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

        $handler = new RefreshHandler(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository([$allChanged, $runModeChanged]),
            $logger,
        );

        $handler(new RefreshCommand());

        self::assertContains(
            ['info', 'Subscription Engine: Subscription "all_changed" run mode changed from "from_beginning" to "from_now".'],
            $logger->records,
        );
        self::assertContains(
            ['info', 'Subscription Engine: Subscription "all_changed" group changed from "default" to "new-group".'],
            $logger->records,
        );
        self::assertContains(
            ['info', 'Subscription Engine: Subscription "all_changed" cleanup tasks changed.'],
            $logger->records,
        );
        self::assertContains(
            ['info', 'Subscription Engine: Subscription "run_mode_changed" run mode changed from "from_beginning" to "from_now".'],
            $logger->records,
        );
        self::assertNotContains(
            ['info', 'Subscription Engine: Subscription "run_mode_changed" cleanup tasks changed.'],
            $logger->records,
        );
    }

    public function testWaitsForSubscriptionClaimedByAnotherWorker(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromNow)]
        class {
        };

        $subscription = new Subscription('test', 'default', RunMode::FromBeginning, Status::Active);
        $criteria = new SubscriptionCriteria();

        $store = $this->createMock(SubscriptionStore::class);
        $store->expects($this->once())->method('find')->with($criteria)->willReturn([$subscription]);
        $store
            ->expects($this->once())
            ->method('inLock')
            ->with($this->isInstanceOf(Closure::class))
            ->willReturnCallback(static fn (Closure $closure): mixed => $closure());
        $store->expects($this->once())->method('claim')->with(['test'], $criteria, true)->willReturn([]);
        $store->expects($this->never())->method('update');

        $handler = new RefreshHandler(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new NullLogger(),
        );

        $result = $handler(new RefreshCommand());

        self::assertEquals([], $result->errors);
    }
}
