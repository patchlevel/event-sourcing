<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use ArrayObject;
use Closure;
use Patchlevel\EventSourcing\Attribute\Partition;
use Patchlevel\EventSourcing\Attribute\PartitionKey;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\ArgumentMetadata;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Subscription\Engine\Error;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnBeforeHandleMessage;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnHandleMessage;
use Patchlevel\EventSourcing\Subscription\Engine\MessageProcessor;
use Patchlevel\EventSourcing\Subscription\Engine\PartitionRouter;
use Patchlevel\EventSourcing\Subscription\Engine\ProcessingStopped;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCallType;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddlewareChain;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\Partitioner\StreamPartitioner;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\InMemorySubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolverContext;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscriber\NoSuitableResolver;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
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
        self::assertSame(1, $subscription->position());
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

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
        );

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));
        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, $message, $subscription);

        self::assertInstanceOf(Error::class, $error);
        self::assertInstanceOf(NoSuitableResolver::class, $error->throwable);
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

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            $eventDispatcher,
            [],
            new NullLogger(),
        );

        $subscription = new Subscription('test', status: Status::Active, position: 0);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertInstanceOf(ProcessingStopped::class, $error);
        self::assertFalse($subscriber->called);
        self::assertSame(0, $handled, 'OnHandleMessage is not dispatched, it would have no success or error');
        self::assertSame(0, $subscription->position(), 'a stopped subscription does not move the position');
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

    public function testMiddlewaresWrapTheSubscribeMethods(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class ($log) {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->log[] = 'subscriber';
            }
        };

        $outer = new class ($log) implements SubscriberMiddleware {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->log[] = 'outer before';
                $next();
                $this->log[] = 'outer after';
            }
        };

        $inner = new class ($log) implements SubscriberMiddleware {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->log[] = 'inner before';
                $next();
                $this->log[] = 'inner after';
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$outer, $inner]),
        );

        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertNull($error);
        self::assertSame(
            ['outer before', 'inner before', 'subscriber', 'inner after', 'outer after'],
            $log->getArrayCopy(),
        );
        self::assertSame(1, $subscription->position());
    }

    public function testMiddlewareGetsTheCallOfTheSubscribeMethods(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
            }
        };

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));
        $subscription = new Subscription('test', status: Status::Active);

        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->once())->method('handle')->with(
            self::callback(static fn (SubscriberCall $call): bool => $call->message === $message
                && $call->subscription === $subscription
                && $call->metadata->id === 'test'
                && $call->type === SubscriberCallType::Subscribe
                && $call->throwable === null),
            self::isInstanceOf(Closure::class),
        );

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $error = $processor->process(1, $message, $subscription);

        self::assertNull($error);
    }

    public function testArgumentsAreResolvedInsideTheMiddlewares(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class ($log) {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(stdClass $argument): void
            {
                $this->log[] = 'subscriber';
            }
        };

        $resolver = new class ($log) implements ArgumentResolver {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            public function resolve(ArgumentMetadata $argument, ArgumentResolverContext $context): stdClass
            {
                $this->log[] = 'resolve';

                return new stdClass();
            }

            public function support(ArgumentMetadata $argument, string $eventClass): bool
            {
                return $argument->type->isIdentifiedBy(stdClass::class);
            }
        };

        $middleware = new class ($log) implements SubscriberMiddleware {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->log[] = 'before';
                $next();
                $this->log[] = 'after';
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [$resolver],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertNull($error);
        self::assertSame(['before', 'resolve', 'subscriber', 'after'], $log->getArrayCopy());
    }

    public function testMiddlewareCanSkipTheSubscriber(): void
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

        $middleware = new class implements SubscriberMiddleware {
            public function handle(SubscriberCall $call, Closure $next): void
            {
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertNull($error);
        self::assertFalse($subscriber->called);
        self::assertSame(1, $subscription->position(), 'a skipped message counts as processed');
    }

    public function testExceptionOfSubscriberPassesThroughTheMiddleware(): void
    {
        $exception = new RuntimeException('subscriber failed');

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class ($exception) {
            public function __construct(
                private readonly RuntimeException $exception,
            ) {
            }

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                throw $this->exception;
            }
        };

        $middleware = new class implements SubscriberMiddleware {
            public bool $closed = false;
            public bool $completed = false;

            public function handle(SubscriberCall $call, Closure $next): void
            {
                try {
                    $next();
                    $this->completed = true;
                } finally {
                    $this->closed = true;
                }
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active, position: 0);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame($exception, $error->throwable);
        self::assertTrue($middleware->closed);
        self::assertFalse($middleware->completed);
        self::assertSame(0, $subscription->position());
    }

    public function testExceptionOfMiddlewareIsAnErrorOfTheSubscription(): void
    {
        $exception = new RuntimeException('middleware failed');

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $called = false;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->called = true;
            }
        };

        $middleware = new class ($exception) implements SubscriberMiddleware {
            public function __construct(
                private readonly RuntimeException $exception,
            ) {
            }

            public function handle(SubscriberCall $call, Closure $next): void
            {
                throw $this->exception;
            }
        };

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active, position: 0);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertInstanceOf(Error::class, $error);
        self::assertSame($exception, $error->throwable);
        self::assertFalse($subscriber->called);
        self::assertSame(0, $subscription->position());
    }

    public function testMiddlewareIsNotCalledWithoutSubscribeMethods(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->never())->method('handle');

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertNull($error);
        self::assertSame(1, $subscription->position());
    }

    public function testMiddlewareIsNotCalledWhenTheSubscriptionIsStopped(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
            }
        };

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(OnBeforeHandleMessage::class, static function (OnBeforeHandleMessage $event): void {
            $event->stop = true;
        });

        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->never())->method('handle');

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            $eventDispatcher,
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active);

        $error = $processor->process(1, Message::create(new ProfileVisited(ProfileId::fromString('1'))), $subscription);

        self::assertInstanceOf(ProcessingStopped::class, $error);
    }

    public function testMiddlewareIsNotCalledWhenTheMessageIsRouted(): void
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

        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->never())->method('handle');

        $processor = new MessageProcessor(
            new MetadataSubscriberAccessorRepository([$subscriber]),
            new EventDispatcher(),
            [],
            new NullLogger(),
            new SubscriberMiddlewareChain([$middleware]),
        );

        $subscription = new Subscription('test', status: Status::Active);
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new StreamNameHeader('profile-1'));

        $error = $processor->process(
            1,
            $message,
            $subscription,
            new PartitionRouter(new SubscriptionManager(new InMemorySubscriptionStore())),
        );

        self::assertNull($error);
        self::assertFalse($subscriber->called);
        self::assertSame(1, $subscription->position());
    }
}
