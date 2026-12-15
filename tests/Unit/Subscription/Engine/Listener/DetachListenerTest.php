<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine\Listener;

use Closure;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnCommand;
use Patchlevel\EventSourcing\Subscription\Engine\Listener\DetachListener;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\InMemorySubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[CoversClass(DetachListener::class)]
final class DetachListenerTest extends TestCase
{
    /** @param list<object> $subscribers */
    private function createListener(DummySubscriptionStore $store, array $subscribers = []): DetachListener
    {
        return new DetachListener(
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository($subscribers),
            new NullLogger(),
        );
    }

    public function testDetachesActiveSubscriptionWithoutSubscriber(): void
    {
        $subscription = new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $listener = $this->createListener($store);
        $listener(new OnCommand(new Run()));

        $store->assertUpdated(
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached),
        );
    }

    public function testDoesNotDetachWhenSubscriberExists(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $subscription = new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $listener = $this->createListener($store, [$subscriber]);
        $listener(new OnCommand(new Run()));

        $store->assertNoChanges();
    }

    public function testIgnoresNonRunCommands(): void
    {
        $subscription = new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active);
        $store = new DummySubscriptionStore([$subscription]);

        $listener = $this->createListener($store);
        $listener(new OnCommand(new Boot()));

        $store->assertNoChanges();
    }

    public function testDetachesPausedAndFinishedSubscriptions(): void
    {
        $paused = new Subscription('paused', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Paused);
        $finished = new Subscription('finished', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Finished);
        $store = new DummySubscriptionStore([$paused, $finished]);

        $listener = $this->createListener($store);
        $listener(new OnCommand(new Run()));

        $store->assertUpdated(
            new Subscription('paused', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached),
            new Subscription('finished', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Detached),
        );
    }

    public function testDetachesEveryPartitionOfTheSubscriber(): void
    {
        $main = new Subscription('test', status: Status::Active);
        $partitions = [];

        foreach ([Status::Booting, Status::Active, Status::Paused, Status::Error, Status::Failed] as $status) {
            $partition = Subscription::partition($main, $status->value, 0);

            match ($status) {
                Status::Booting => $partition->booting(),
                Status::Active => $partition->active(),
                Status::Paused => $partition->pause(),
                Status::Error => $partition->error('broken'),
                default => $partition->failed('broken'),
            };

            $partitions[] = $partition;
        }

        $store = new InMemorySubscriptionStore([$main, ...$partitions]);

        $listener = new DetachListener(new SubscriptionManager($store), new MetadataSubscriberAccessorRepository([]));
        $listener(new OnCommand(new Run()));

        self::assertSame(Status::Detached, $store->get('test')->status());

        foreach ($partitions as $partition) {
            self::assertSame(Status::Detached, $store->get($partition->id())->status(), $partition->id());
        }
    }

    public function testDoesNotLookForPartitionsWhenNothingIsDetached(): void
    {
        $store = $this->createMock(SubscriptionStore::class);
        $store
            ->expects($this->once())
            ->method('find')
            ->with(self::callback(static function (SubscriptionCriteria $criteria): bool {
                self::assertNull($criteria->ids);
                self::assertNull($criteria->groups);
                self::assertSame([Status::Active, Status::Paused, Status::Finished], $criteria->status);
                self::assertFalse($criteria->partitions);

                return true;
            }))
            ->willReturn([]);
        $store->expects($this->never())->method('claim');
        $store->expects($this->never())->method('update');

        $listener = new DetachListener(new SubscriptionManager($store), new MetadataSubscriberAccessorRepository([]));
        $listener(new OnCommand(new Run()));
    }

    public function testClaimsAndUpdatesThePartitionsOfADetachedSubscription(): void
    {
        $main = new Subscription('test', status: Status::Active);
        $partition = Subscription::partition($main, 'a', 0);

        $findCriteria = [];
        $claims = [];
        $updated = [];

        $store = $this->createMock(SubscriptionStore::class);
        $store
            ->expects($this->exactly(2))
            ->method('find')
            ->willReturnCallback(static function (SubscriptionCriteria $criteria) use (&$findCriteria, $main, $partition): array {
                $findCriteria[] = $criteria;

                return $criteria->partitions === true ? [$partition] : [$main];
            });
        $store
            ->expects($this->exactly(2))
            ->method('inLock')
            ->with(self::isInstanceOf(Closure::class))
            ->willReturnCallback(static fn (Closure $closure): mixed => $closure());
        $store
            ->expects($this->exactly(2))
            ->method('claim')
            ->willReturnCallback(static function (array $ids, SubscriptionCriteria $criteria, bool $wait) use (&$claims, $main, $partition): array {
                $claims[] = [$ids, $wait];

                return $criteria->partitions === true ? [$partition] : [$main];
            });
        $store
            ->expects($this->exactly(2))
            ->method('update')
            ->willReturnCallback(static function (Subscription ...$subscriptions) use (&$updated): void {
                foreach ($subscriptions as $subscription) {
                    $updated[] = [$subscription->id(), $subscription->status()];
                }
            });

        $listener = new DetachListener(new SubscriptionManager($store), new MetadataSubscriberAccessorRepository([]));
        $listener(new OnCommand(new Run()));

        self::assertCount(2, $findCriteria);
        self::assertSame(['test'], $findCriteria[1]->ids);
        self::assertNull($findCriteria[1]->groups);
        self::assertSame(
            [
                Status::New,
                Status::Booting,
                Status::Active,
                Status::Paused,
                Status::Finished,
                Status::Error,
                Status::Failed,
            ],
            $findCriteria[1]->status,
        );
        self::assertTrue($findCriteria[1]->partitions);
        self::assertSame([[['test'], false], [['test#a'], true]], $claims);
        self::assertSame([['test', Status::Detached], ['test#a', Status::Detached]], $updated);
    }
}
