<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Subscriber\ArgumentResolver;

use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\ArgumentMetadata;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadata;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\InMemoryStore;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolverContext;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\EventEmitterResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\EventEmitter\EventEmitter;
use Patchlevel\EventSourcing\Subscription\Subscriber\EventEmitter\NoopEventEmitter;
use Patchlevel\EventSourcing\Subscription\Subscriber\EventEmitter\StoreEventEmitter;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\TypeInfo\Type;

#[CoversClass(EventEmitterResolver::class)]
final class EventEmitterResolverTest extends TestCase
{
    public function testSupport(): void
    {
        $resolver = new EventEmitterResolver($this->createMock(Store::class));

        self::assertTrue(
            $resolver->support(
                new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
                ProfileVisited::class,
            ),
        );

        self::assertFalse(
            $resolver->support(
                new ArgumentMetadata('foo', Type::object(ProfileVisited::class)),
                ProfileVisited::class,
            ),
        );
    }

    public function testResolveDuringRunReturnsDefaultEmitter(): void
    {
        $resolver = new EventEmitterResolver($this->createMock(Store::class));

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            $this->context(Status::Active),
        );

        self::assertInstanceOf(StoreEventEmitter::class, $emitter);
    }

    public function testResolvedEmitterEmitsToSubscriptionStream(): void
    {
        $store = new InMemoryStore();
        $resolver = new EventEmitterResolver($store);

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            $this->context(Status::Active),
        );

        $emitter->emit([new stdClass()]);

        self::assertSame(['subscription_foo'], $store->streams());
    }

    public function testResolvedEmitterDecoratesTheEvents(): void
    {
        $event = new stdClass();

        $message = Message::create($event)->withHeader(new StreamNameHeader('subscription_foo'));
        $decoratedMessage = Message::create($event)->withHeader(new StreamNameHeader('decorated'));

        $decorator = $this->createMock(MessageDecorator::class);
        $decorator->expects($this->once())->method('__invoke')->with($message)->willReturn($decoratedMessage);

        $store = $this->createMock(Store::class);
        $store->expects($this->once())->method('save')->with($decoratedMessage);

        $resolver = new EventEmitterResolver($store, $decorator);

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            new ArgumentResolverContext(
                new Message(new stdClass()),
                new Subscription('foo', status: Status::Active),
                new SubscriberMetadata('foo'),
            ),
        );

        $emitter->emit([$event]);
    }

    public function testPartitionEmitsToTheStreamOfItsSubscriber(): void
    {
        $store = new InMemoryStore();
        $resolver = new EventEmitterResolver($store);

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            new ArgumentResolverContext(
                new Message(new stdClass()),
                Subscription::partition(new Subscription('foo', status: Status::Active), 'tenant-a', 0),
                new SubscriberMetadata('foo'),
            ),
        );

        $emitter->emit([new stdClass()]);

        self::assertSame(['subscription_foo'], $store->streams());
    }

    public function testResolveDuringBootReturnsNoopByDefault(): void
    {
        $resolver = new EventEmitterResolver($this->createMock(Store::class));

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            $this->context(Status::Booting),
        );

        self::assertInstanceOf(NoopEventEmitter::class, $emitter);
    }

    public function testEnableEventEmittingDuringBoot(): void
    {
        $resolver = new EventEmitterResolver($this->createMock(Store::class));

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            $this->context(Status::Booting, enableEventEmittingDuringBoot: true),
        );

        self::assertInstanceOf(StoreEventEmitter::class, $emitter);
    }

    public function testDisableEventEmitting(): void
    {
        $resolver = new EventEmitterResolver($this->createMock(Store::class));

        $emitter = $resolver->resolve(
            new ArgumentMetadata('emitter', Type::object(EventEmitter::class)),
            $this->context(Status::Active, disableEventEmitting: true),
        );

        self::assertInstanceOf(NoopEventEmitter::class, $emitter);
    }

    private function context(
        Status $status,
        bool $enableEventEmittingDuringBoot = false,
        bool $disableEventEmitting = false,
    ): ArgumentResolverContext {
        return new ArgumentResolverContext(
            new Message(new stdClass()),
            new Subscription('foo', status: $status),
            new SubscriberMetadata(
                'foo',
                enableEventEmittingDuringBoot: $enableEventEmittingDuringBoot,
                disableEventEmitting: $disableEventEmitting,
            ),
        );
    }
}
