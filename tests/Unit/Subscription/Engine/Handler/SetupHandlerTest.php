<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine\Handler;

use Closure;
use Patchlevel\EventSourcing\Attribute\OnFailed;
use Patchlevel\EventSourcing\Attribute\RetryStrategy as RetryStrategyName;
use Patchlevel\EventSourcing\Attribute\Setup;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup as SetupCommand;
use Patchlevel\EventSourcing\Subscription\Engine\Handler\SetupHandler;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\NoRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessor;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Subscription\SubscriptionError;
use Patchlevel\EventSourcing\Subscription\ThrowableToErrorContextTransformer;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Stringable;

#[CoversClass(SetupHandler::class)]
final class SetupHandlerTest extends TestCase
{
    /** @param list<object> $subscribers */
    private function createHandler(
        MessageLoader $messageLoader,
        DummySubscriptionStore $store,
        array $subscribers = [],
        RetryStrategyRepository|null $retryStrategyRepository = null,
    ): SetupHandler {
        return new SetupHandler(
            $messageLoader,
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository($subscribers),
            $retryStrategyRepository ?? new RetryStrategyRepository([
                RetryStrategyRepository::DEFAULT_STRATEGY_NAME => new ClockBasedRetryStrategy(),
                'no_retry' => new NoRetryStrategy(),
            ]),
            new NullLogger(),
        );
    }

    public function testNothingToSetup(): void
    {
        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->never())->method('load');

        $store = new DummySubscriptionStore();
        $handler = $this->createHandler($messageLoader, $store);

        $result = $handler(new SetupCommand());

        $store->assertNoChanges();
        self::assertEquals([], $result->errors);
    }

    public function testSetupWithoutCreateMethod(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Booting),
        );
    }

    public function testSetupWithCreateMethod(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $created = false;

            #[Setup]
            public function create(): void
            {
                $this->created = true;
            }
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Booting),
        );

        self::assertTrue($subscriber->created);
    }

    public function testSetupWithCreateError(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public function __construct(
                public readonly RuntimeException $exception = new RuntimeException('ERROR'),
            ) {
            }

            #[Setup]
            public function create(): void
            {
                throw $this->exception;
            }
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals($subscriptionId, $error->subscriptionId);
        self::assertEquals('ERROR', $error->message);
        self::assertInstanceOf(RuntimeException::class, $error->throwable);

        $store->assertUpdated(
            new Subscription(
                $subscriptionId,
                Subscription::DEFAULT_GROUP,
                RunMode::FromBeginning,
                Status::Error,
                0,
                new SubscriptionError(
                    'ERROR',
                    Status::New,
                    ThrowableToErrorContextTransformer::transform($subscriber->exception),
                ),
            ),
        );
    }

    public function testSetupWithCreateErrorNoRetry(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        #[RetryStrategyName('no_retry')]
        class {
            public function __construct(
                public readonly RuntimeException $exception = new RuntimeException('ERROR'),
            ) {
            }

            #[Setup]
            public function create(): void
            {
                throw $this->exception;
            }
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals($subscriptionId, $error->subscriptionId);
        self::assertEquals('ERROR', $error->message);
        self::assertInstanceOf(RuntimeException::class, $error->throwable);

        $store->assertUpdated(
            new Subscription(
                $subscriptionId,
                Subscription::DEFAULT_GROUP,
                RunMode::FromBeginning,
                Status::Failed,
                0,
                new SubscriptionError(
                    'ERROR',
                    Status::New,
                    ThrowableToErrorContextTransformer::transform($subscriber->exception),
                ),
            ),
        );
    }

    public function testSetupWithCreateErrorRecoveryNotPossible(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        #[RetryStrategyName('no_retry')]
        class {
            public function __construct(
                public readonly RuntimeException $exception = new RuntimeException('ERROR'),
            ) {
            }

            #[Setup]
            public function create(): void
            {
                throw $this->exception;
            }

            #[OnFailed]
            public function onFailed(): void
            {
            }
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertCount(1, $result->errors);

        $error = $result->errors[0];

        self::assertEquals($subscriptionId, $error->subscriptionId);
        self::assertEquals('ERROR', $error->message);
        self::assertInstanceOf(RuntimeException::class, $error->throwable);

        $store->assertUpdated(
            new Subscription(
                $subscriptionId,
                Subscription::DEFAULT_GROUP,
                RunMode::FromBeginning,
                Status::Failed,
                0,
                new SubscriptionError(
                    'ERROR',
                    Status::New,
                    ThrowableToErrorContextTransformer::transform($subscriber->exception),
                ),
            ),
        );
    }

    public function testSetupWithSkipBooting(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand(skipBooting: true));

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        );
    }

    public function testSetupWithFromNow(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromNow)]
        class {
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromNow, Status::New),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromNow, Status::Active, 1),
        );
    }

    public function testSetupWithFromNowWithEmptyStream(): void
    {
        $subscriptionId = 'test';
        $subscriber = new #[Subscriber('test', RunMode::FromNow)]
        class {
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(0);

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromNow, Status::New),
        ]);

        $handler = $this->createHandler($messageLoader, $store, [$subscriber]);
        $result = $handler(new SetupCommand());

        self::assertEquals([], $result->errors);

        $store->assertUpdated(
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromNow, Status::Active, 0),
        );
    }

    public function testSetupWithMissingSubscriber(): void
    {
        $subscriptionId = 'test';

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->willReturn(0);

        $store = new DummySubscriptionStore([new Subscription($subscriptionId)]);
        $handler = $this->createHandler($messageLoader, $store);

        $result = $handler(new SetupCommand());

        self::assertCount(1, $result->errors);
        self::assertSame($subscriptionId, $result->errors[0]->subscriptionId);
        self::assertSame('Subscriber with the subscription id "test" not found.', $result->errors[0]->message);
        self::assertCount(1, $store->updatedSubscriptions);
        self::assertTrue($store->updatedSubscriptions[0]->isError());
    }

    public function testLogging(): void
    {
        $fromBeginning = new #[Subscriber('from_beginning', RunMode::FromBeginning)]
        class {
        };

        $fromNow = new #[Subscriber('from_now', RunMode::FromNow)]
        class {
        };

        $failing = new #[Subscriber('failing', RunMode::FromBeginning)]
        class {
            #[Setup]
            public function create(): void
            {
                throw new RuntimeException('ERROR');
            }
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('lastIndex')->with()->willReturn(1);

        $store = new DummySubscriptionStore([
            new Subscription('from_beginning', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New),
            new Subscription('from_now', Subscription::DEFAULT_GROUP, RunMode::FromNow, Status::New),
            new Subscription('failing', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New),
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

        $handler = new SetupHandler(
            $messageLoader,
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository([$fromBeginning, $fromNow, $failing]),
            new RetryStrategyRepository([
                RetryStrategyRepository::DEFAULT_STRATEGY_NAME => new ClockBasedRetryStrategy(),
            ]),
            $logger,
        );

        $result = $handler(new SetupCommand());

        self::assertCount(1, $result->errors);
        self::assertContains(
            [
                'debug',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" for "from_beginning" has been set up, set to booting.',
            ],
            $logger->records,
        );
        self::assertContains(
            [
                'debug',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" for "from_now" has been set up, set to active.',
            ],
            $logger->records,
        );
        self::assertContains(
            [
                'error',
                'Subscription Engine: Subscriber "' . MetadataSubscriberAccessor::class . '" for "failing" has an error in the setup method: ERROR',
            ],
            $logger->records,
        );
    }

    public function testWaitsForSubscriptionClaimedByAnotherWorker(): void
    {
        $subscription = new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::New);
        $criteria = new SubscriptionCriteria(status: [Status::New], partitions: false);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->never())->method('lastIndex');

        $store = $this->createMock(SubscriptionStore::class);
        $store->expects($this->once())->method('find')->with($criteria)->willReturn([$subscription]);
        $store
            ->expects($this->once())
            ->method('inLock')
            ->with($this->isInstanceOf(Closure::class))
            ->willReturnCallback(static fn (Closure $closure): mixed => $closure());
        $store->expects($this->once())->method('claim')->with(['test'], $criteria, true)->willReturn([]);
        $store->expects($this->never())->method('update');

        $handler = new SetupHandler(
            $messageLoader,
            new SubscriptionManager($store),
            new MetadataSubscriberAccessorRepository([]),
            new RetryStrategyRepository([
                RetryStrategyRepository::DEFAULT_STRATEGY_NAME => new ClockBasedRetryStrategy(),
            ]),
            new NullLogger(),
        );

        $result = $handler(new SetupCommand());

        self::assertEquals([], $result->errors);
    }
}
