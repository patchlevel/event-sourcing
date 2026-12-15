<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\PartitionKey;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\ArgumentMetadata;
use Patchlevel\EventSourcing\Subscription\Engine\Error;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnBeforeHandleMessage;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnHandleMessage;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnHandleMessageError;
use Patchlevel\EventSourcing\Subscription\Engine\MessageProcessor;
use Patchlevel\EventSourcing\Subscription\Engine\ProcessingStopped;
use Patchlevel\EventSourcing\Subscription\Engine\UnexpectedError;
use Patchlevel\EventSourcing\Subscription\Partitioner\StreamPartitioner;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolverContext;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessor;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscriber\NoSuitableResolver;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(MessageProcessor::class)]
final class MessageProcessorTest extends TestCase
{
    public function testProcessInvokesSubscribeMethod(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public ProfileVisited|null $event = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->event = $event;
            }
        };

        $event = new ProfileVisited(ProfileId::fromString('1'));
        $message = Message::create($event);
        $subscription = new Subscription('test', status: Status::Active);

        $handled = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(OnHandleMessage::class, static function (OnHandleMessage $event) use (&$handled): void {
            $handled[] = [$event->subscription, $event->message];
        });

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            $eventDispatcher,
            [],
            $logger,
        );

        $error = $processor->process(1, $message, $subscription);

        self::assertNull($error);
        self::assertSame($event, $subscriber->event);
        self::assertSame(1, $subscription->position());
        self::assertSame([[$subscription, $message]], $handled);
        self::assertContains(
            [
                'debug',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" for "test" processed the event "' . ProfileVisited::class . '".',
            ],
            $logger->records,
        );
    }

    public function testProcessResolvesMessageArgument(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public Message|null $message = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(Message $message): void
            {
                $this->message = $message;
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
        );

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));
        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, $message, $subscription);

        self::assertNull($error);
        self::assertSame($message, $subscriber->message);
    }

    public function testProcessResolvesMultipleArguments(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public ProfileVisited|null $event = null;
            public Message|null $message = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event, Message $message): void
            {
                $this->event = $event;
                $this->message = $message;
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
        );

        $event = new ProfileVisited(ProfileId::fromString('1'));
        $message = Message::create($event);
        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, $message, $subscription);

        self::assertNull($error);
        self::assertSame($event, $subscriber->event);
        self::assertSame($message, $subscriber->message);
    }

    public function testProcessReturnsErrorWhenArgumentCannotBeResolved(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event, int $unresolved): void
            {
            }
        };

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));
        $subscription = new Subscription('test', status: Status::Active);

        $failed = [];
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(OnHandleMessageError::class, static function (OnHandleMessageError $event) use (&$failed): void {
            $failed[] = [$event->subscription, $event->throwable, $event->message, $event->index];
        });

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            $eventDispatcher,
            [],
            $logger,
        );

        $error = $processor->process(1, $message, $subscription);

        self::assertInstanceOf(Error::class, $error);
        self::assertInstanceOf(NoSuitableResolver::class, $error->throwable);
        self::assertSame([[$subscription, $error->throwable, $message, 1]], $failed);
        self::assertContains(
            [
                'error',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" for "test" could not process the event "' . ProfileVisited::class . '": ' . $error->message,
            ],
            $logger->records,
        );
    }

    public function testListenerCanStopTheSubscription(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $called = false;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->called = true;
            }
        };

        $handled = 0;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(OnBeforeHandleMessage::class, static function (OnBeforeHandleMessage $event): void {
            $event->stop = true;
        });
        $eventDispatcher->addListener(OnHandleMessage::class, static function () use (&$handled): void {
            $handled++;
        });

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            $eventDispatcher,
            [],
            $logger,
        );

        $subscription = new Subscription('test', status: Status::Active, position: 0);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertInstanceOf(ProcessingStopped::class, $error);
        self::assertFalse($subscriber->called);
        self::assertSame(0, $handled, 'OnHandleMessage is not dispatched, it would have no success or error');
        self::assertSame(0, $subscription->position(), 'a stopped subscription does not move the position');
        self::assertContains(
            ['debug', 'Subscription Engine: Subscription "test" stopped before the event "' . ProfileVisited::class . '".'],
            $logger->records,
        );
    }

    public function testPartitionGetsItsPartitionKey(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        #[Partition(new StreamPartitioner())]
        class {
            public string|null $partitionKey = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event, #[PartitionKey]
            string $partitionKey,): void
            {
                $this->partitionKey = $partitionKey;
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
        );

        $partition = Subscription::partition(new Subscription('test', status: Status::Active), 'tenant-a', 0);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $partition);

        self::assertNull($error);
        self::assertSame('tenant-a', $subscriber->partitionKey);
    }

    public function testPartitionedSubscriptionNeedsRouter(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        #[Partition(new StreamPartitioner())]
        class {
            public bool $called = false;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->called = true;
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
        );

        $subscription = new Subscription('test', status: Status::Active);

        $this->expectException(UnexpectedError::class);
        $this->expectExceptionMessage('The partitioned subscription "test" needs a router.');

        $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);
    }

    public function testResolverIsLookedUpOnlyOncePerSubscribeMethod(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            /** @var list<ProfileVisited> */
            public array $events = [];

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->events[] = $event;
            }
        };

        $event = new ProfileVisited(ProfileId::fromString('1'));
        $message = Message::create($event);

        $resolver = $this->createMock(ArgumentResolver::class);
        $resolver
            ->expects($this->once())
            ->method('support')
            ->with($this->isInstanceOf(ArgumentMetadata::class), ProfileVisited::class)
            ->willReturn(true);
        $resolver
            ->expects($this->exactly(2))
            ->method('resolve')
            ->with($this->isInstanceOf(ArgumentMetadata::class), $this->isInstanceOf(ArgumentResolverContext::class))
            ->willReturn($event);

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [$resolver],
            new NullLogger(),
        );

        $subscription = new Subscription('test', status: Status::Active);

        self::assertNull($processor->process(1, $message, $subscription));
        self::assertNull($processor->process(2, $message, $subscription));
        self::assertSame([$event, $event], $subscriber->events);
    }
}
