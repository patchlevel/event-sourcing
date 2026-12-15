<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine\Handler;

use Closure;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Reactivate as ReactivateCommand;
use Patchlevel\EventSourcing\Subscription\Engine\Handler\ReactivateHandler;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessor;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Subscription\SubscriptionError;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;

#[CoversClass(ReactivateHandler::class)]
final class ReactivateHandlerTest extends TestCase
{
    /** @param list<object> $subscribers */
    private function createHandler(DummySubscriptionStore $store, array $subscribers = []): ReactivateHandler
    {
        return new ReactivateHandler(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository($subscribers),
            new NullLogger(),
        );
    }

    public function testReactivateError(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $store = new DummySubscriptionStore([
            new Subscription(
                $subscriptionId,
                Subscription::DEFAULT_GROUP,
                RunMode::FromBeginning,
                Status::Error,
                0,
                new SubscriptionError('ERROR', Status::New),
            ),
        ]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New, 0),
        );
    }

    public function testReactivateDetached(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached),
        ]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        );
    }

    public function testReactivatePaused(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Paused),
        ]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        );
    }

    public function testReactivateFinished(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Finished),
        ]);

        $handler = $this->createHandler($store, [$subscriber]);
        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        );
    }

    public function testReactivateWithMissingSubscriber(): void
    {
        $subscriptionId = 'test';

        $store = new DummySubscriptionStore([
            new Subscription(
                $subscriptionId,
                status: Status::Paused,
            ),
        ]);

        $handler = $this->createHandler($store);
        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);
        self::assertSame([], $store->updatedSubscriptions);
    }

    public function testLogging(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $store = new DummySubscriptionStore([
            new Subscription('missing', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Paused),
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Paused),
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

        $handler = new ReactivateHandler(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository([$subscriber]),
            $logger,
        );

        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);
        self::assertContains(
            ['debug', 'Subscription Engine: Subscriber for "missing" not found, skipped.'],
            $logger->records,
        );
        self::assertContains(
            [
                'info',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" for "test" is reactivated.',
            ],
            $logger->records,
        );
    }

    public function testWaitsForSubscriptionClaimedByAnotherWorker(): void
    {
        $subscription = new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Paused);
        $criteria = new SubscriptionCriteria(
            status: [Status::Error, Status::Failed, Status::Detached, Status::Paused, Status::Finished],
        );

        $store = $this->createMock(SubscriptionStore::class);
        $store->expects($this->once())->method('find')->with($criteria)->willReturn([$subscription]);
        $store
            ->expects($this->once())
            ->method('inLock')
            ->with($this->isInstanceOf(Closure::class))
            ->willReturnCallback(static fn (Closure $closure): mixed => $closure());
        $store->expects($this->once())->method('claim')->with(['test'], $criteria, true)->willReturn([]);
        $store->expects($this->never())->method('update');

        $handler = new ReactivateHandler(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository([]),
            new NullLogger(),
        );

        $result = $handler(new ReactivateCommand());

        self::assertEquals([], $result->errors);
    }
}
