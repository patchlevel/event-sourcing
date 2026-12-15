<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Aggregate;

use Patchlevel\EventSourcing\Aggregate\AggregateRootAttributeBehaviour;
use Patchlevel\EventSourcing\Aggregate\AggregateRootBehaviour;
use Patchlevel\EventSourcing\Aggregate\AggregateRootIdNotSupported;
use Patchlevel\EventSourcing\Aggregate\AggregateRootMetadataAwareBehaviour;
use Patchlevel\EventSourcing\Aggregate\ApplyMethodNotFound;
use Patchlevel\EventSourcing\Aggregate\BasicAggregateRoot;
use Patchlevel\EventSourcing\Aggregate\MetadataNotPossible;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadata;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\DuplicateApplyMethod;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Email;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ItemAdded;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Message;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\MessageId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Order;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\OrderCreated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\OrderId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\PaymentConfirmed;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileInvalid;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileWithBrokenId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileWithSuppressAll;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[CoversClass(BasicAggregateRoot::class)]
#[CoversTrait(AggregateRootBehaviour::class)]
#[CoversTrait(AggregateRootAttributeBehaviour::class)]
#[CoversTrait(AggregateRootMetadataAwareBehaviour::class)]
final class AggregateRootTest extends TestCase
{
    public function testApplyMethod(): void
    {
        $id = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $profile = Profile::createProfile($id, $email);

        self::assertSame($id, $profile->aggregateRootId());
        self::assertSame(1, $profile->playhead());
        self::assertEquals($id, $profile->id());
        self::assertEquals($email, $profile->email());
        self::assertSame(0, $profile->visited());

        $events = $profile->releaseEvents();

        self::assertCount(1, $events);

        $event = $events[0];

        self::assertInstanceOf(ProfileCreated::class, $event);
        self::assertEquals($id, $event->profileId);
        self::assertEquals($email, $event->email);
    }

    public function testCreateFromMessages(): void
    {
        $id = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $profile = Profile::createFromEvents([new ProfileCreated($id, $email)]);

        self::assertSame($id, $profile->aggregateRootId());
        self::assertSame(1, $profile->playhead());
        self::assertEquals($id, $profile->id());
        self::assertEquals($email, $profile->email());
        self::assertSame(0, $profile->visited());

        $messages = $profile->releaseEvents();

        self::assertCount(0, $messages);
    }

    public function testMultipleApplyOnOneMethod(): void
    {
        $id = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $target = ProfileId::fromString('2');

        $profile = Profile::createProfile($id, $email);
        $profile->visitProfile($target);

        self::assertSame($id, $profile->aggregateRootId());
        self::assertSame(2, $profile->playhead());
        self::assertEquals($id, $profile->id());
        self::assertEquals($email, $profile->email());
        self::assertSame(1, $profile->visited());

        $events = $profile->releaseEvents();

        self::assertCount(2, $events);
    }

    public function testEventWithoutApplyMethod(): void
    {
        $this->expectException(ApplyMethodNotFound::class);

        $profileId = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $messageId = MessageId::fromString('2');

        $profile = Profile::createProfile($profileId, $email);

        $events = $profile->releaseEvents();

        self::assertCount(1, $events);
        self::assertSame(1, $profile->playhead());

        $profile->publishMessage(
            Message::create(
                $messageId,
                'foo',
            ),
        );
    }

    public function testSuppressEvent(): void
    {
        $profileId = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $messageId = MessageId::fromString('2');

        $profile = Profile::createProfile($profileId, $email);

        $events = $profile->releaseEvents();

        self::assertCount(1, $events);
        self::assertSame(1, $profile->playhead());

        $profile->deleteMessage($messageId);
    }

    public function testSuppressAll(): void
    {
        $profileId = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $profile = ProfileWithSuppressAll::createProfile($profileId, $email);

        $events = $profile->releaseEvents();

        self::assertCount(1, $events);
        self::assertSame(1, $profile->playhead());
    }

    public function testDuplicateApplyMethods(): void
    {
        $this->expectException(DuplicateApplyMethod::class);

        $profileId = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        ProfileInvalid::createProfile($profileId, $email);
    }

    public function testMetadata(): void
    {
        $metadata = Profile::metadata();

        self::assertInstanceOf(AggregateRootMetadata::class, $metadata);
    }

    public function testMetadataNotPossible(): void
    {
        $this->expectException(MetadataNotPossible::class);

        BasicAggregateRoot::metadata();
    }

    public function testCachedAggregateId(): void
    {
        $profileId = ProfileId::fromString('1');
        $email = Email::fromString('hallo@patchlevel.de');

        $profile = Profile::createProfile($profileId, $email);
        $id = $profile->aggregateRootId();

        self::assertSame($profileId, $id);
        self::assertSame($id, $profile->aggregateRootId());
    }

    public function testInvalidAggregateId(): void
    {
        $aggregate = ProfileWithBrokenId::create();

        $this->expectException(AggregateRootIdNotSupported::class);
        $aggregate->aggregateRootId();
    }

    #[RunInSeparateProcess]
    public function testUpdateMetadataFactory(): void
    {
        $newFactory = new class implements AggregateRootMetadataFactory {
            public bool $called = false;

            public function metadata(string $aggregate): AggregateRootMetadata
            {
                $this->called = true;

                return new AggregateRootMetadata($aggregate, 'name', 'id', [], [], false, null, []);
            }
        };

        Profile::setMetadataFactory($newFactory);
        self::assertFalse($newFactory->called);
        Profile::getMetadata();
        self::assertTrue($newFactory->called);
    }

    public function testApplyMethodWithMultipleChildren(): void
    {
        $id = OrderId::fromString('1');
        $order = Order::create($id);

        self::assertSame($id, $order->aggregateRootId());
        self::assertSame(1, $order->playhead());
        self::assertEquals($id, $order->id());
        self::assertEquals(0, $order->countItem('foo'));
        self::assertEquals(0, $order->countItem('bar'));
        self::assertEquals(0, $order->countAll());
        self::assertFalse($order->isPayed());

        $events = $order->releaseEvents();
        self::assertCount(1, $events);

        $event = $events[0];

        self::assertInstanceOf(OrderCreated::class, $event);
        self::assertEquals($id, $event->orderId);

        $order->addItem('foo', 2);
        self::assertEquals(2, $order->countItem('foo'));
        self::assertEquals(0, $order->countItem('bar'));
        self::assertEquals(2, $order->countAll());

        $order->confirmPayment();
        self::assertTrue($order->isPayed());

        $events = $order->releaseEvents();
        self::assertCount(2, $events);

        $event = $events[0];

        self::assertInstanceOf(ItemAdded::class, $event);
        self::assertEquals('foo', $event->productId);
        self::assertEquals(2, $event->quantity);

        $event = $events[1];

        self::assertInstanceOf(PaymentConfirmed::class, $event);
    }
}
