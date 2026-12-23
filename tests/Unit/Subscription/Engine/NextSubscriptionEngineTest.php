<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use Patchlevel\EventSourcing\Attribute\BatchBegin;
use Patchlevel\EventSourcing\Attribute\BatchFlush;
use Patchlevel\EventSourcing\Attribute\RetryStrategy;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Stream;
use Patchlevel\EventSourcing\Metadata\Subscriber\ArgumentMetadata;
use Patchlevel\EventSourcing\Subscription\Engine\AlreadyProcessing;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Pause;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnResult;
use Patchlevel\EventSourcing\Subscription\Engine\Handler\PauseHandler;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolver;
use Patchlevel\EventSourcing\Subscription\Subscriber\ArgumentResolver\ArgumentResolverContext;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Subscription\SubscriptionError;
use Patchlevel\EventSourcing\Subscription\ThrowableToErrorContextTransformer;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Stringable;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[CoversClass(DefaultSubscriptionEngine::class)]
final class NextSubscriptionEngineTest extends TestCase
{
    public function testAlreadyProcessingOnBoot(): void
    {
        $subscriptionId = 'test';

        $engine = null;

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public DefaultSubscriptionEngine|null $engine = null;

            #[Subscribe(ProfileVisited::class)]
            public function handle(): void
            {
                $this->engine?->execute(new Boot());
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Booting),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            logger: new NullLogger(),
        );

        $subscriber->engine = $engine;

        $result = $engine->execute(new Boot());

        self::assertCount(1, $result->errors);
        self::assertInstanceOf(AlreadyProcessing::class, $result->errors[0]->throwable);
    }

    public function testAlreadyProcessingOnRun(): void
    {
        $subscriptionId = 'test';

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public DefaultSubscriptionEngine|null $engine = null;

            #[Subscribe(ProfileVisited::class)]
            public function handle(): void
            {
                $this->engine?->execute(new Run());
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription($subscriptionId, Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            logger: new NullLogger(),
        );

        $subscriber->engine = $engine;

        $result = $engine->execute(new Run());

        self::assertCount(1, $result->errors);
        self::assertInstanceOf(AlreadyProcessing::class, $result->errors[0]->throwable);
    }

    public function testLogging(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->never())->method('load');

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            new DummySubscriptionStore(),
            new MetadataSubscriberAccessorRepository([]),
            logger: $logger,
        );

        $engine->execute(new Pause());

        self::assertContains(
            ['debug', 'Subscription Engine: ' . Pause::class . ' command received.'],
            $logger->records,
        );
        self::assertContains(
            ['debug', 'Subscription Engine: ' . Pause::class . ' command handled by ' . PauseHandler::class],
            $logger->records,
        );
        self::assertContains(
            ['debug', 'Subscription Engine: ' . Pause::class . ' command processed.'],
            $logger->records,
        );
    }

    public function testLoggingAlreadyProcessing(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public DefaultSubscriptionEngine|null $engine = null;

            #[Subscribe(ProfileVisited::class)]
            public function handle(): void
            {
                $this->engine?->execute(new Run());
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            logger: $logger,
        );

        $subscriber->engine = $engine;

        $engine->execute(new Run());

        self::assertContains(['error', 'Subscription Engine: Already processing, skip.'], $logger->records);
    }

    public function testDispatchResultEvent(): void
    {
        $listener = new class {
            public OnResult|null $event = null;

            public function __invoke(OnResult $event): void
            {
                $this->event = $event;
            }
        };

        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(OnResult::class, $listener);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->never())->method('load');

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            new DummySubscriptionStore(),
            new MetadataSubscriberAccessorRepository([]),
            eventDispatcher: $eventDispatcher,
        );

        $command = new Pause();
        $result = $engine->execute($command);

        self::assertEquals(new OnResult($command, $result), $listener->event);
    }

    public function testRetryOnError(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public function __construct(
                public readonly RuntimeException $exception = new RuntimeException('ERROR'),
            ) {
            }

            #[Subscribe(ProfileVisited::class)]
            public function handle(): void
            {
                throw $this->exception;
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
        );

        $result = $engine->execute(new Run());

        self::assertCount(1, $result->errors);

        $store->assertUpdated(
            new Subscription(
                'test',
                Subscription::DEFAULT_GROUP,
                RunMode::FromBeginning,
                Status::Error,
                0,
                new SubscriptionError('ERROR', Status::Active, ThrowableToErrorContextTransformer::transform($subscriber->exception)),
            ),
        );
    }

    public function testFailOnErrorWithoutRetry(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        #[RetryStrategy('no_retry')]
        class {
            public function __construct(
                public readonly RuntimeException $exception = new RuntimeException('ERROR'),
            ) {
            }

            #[Subscribe(ProfileVisited::class)]
            public function handle(): void
            {
                throw $this->exception;
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
        );

        $result = $engine->execute(new Run());

        self::assertCount(1, $result->errors);

        $store->assertUpdated(
            new Subscription(
                'test',
                Subscription::DEFAULT_GROUP,
                RunMode::FromBeginning,
                Status::Failed,
                0,
                new SubscriptionError('ERROR', Status::Active, ThrowableToErrorContextTransformer::transform($subscriber->exception)),
            ),
        );
    }

    public function testBatching(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public object|null $flushed = null;

            #[Subscribe(ProfileVisited::class)]
            public function handle(): void
            {
            }

            #[BatchBegin]
            public function begin(): object
            {
                return new stdClass();
            }

            #[BatchFlush]
            public function flush(object $state): void
            {
                $this->flushed = $state;
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
        );

        $result = $engine->execute(new Run());

        self::assertSame([], $result->errors);
        self::assertInstanceOf(stdClass::class, $subscriber->flushed);
    }

    public function testCustomArgumentResolver(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public stdClass|null $custom = null;

            #[Subscribe(ProfileVisited::class)]
            public function handle(stdClass $custom): void
            {
                $this->custom = $custom;
            }
        };

        $resolver = new class implements ArgumentResolver {
            public function __construct(
                public readonly stdClass $value = new stdClass(),
            ) {
            }

            public function resolve(ArgumentMetadata $argument, ArgumentResolverContext $context): mixed
            {
                return $this->value;
            }

            public function support(ArgumentMetadata $argument, string $eventClass): bool
            {
                return $argument->name === 'custom';
            }
        };

        $store = new DummySubscriptionStore([
            new Subscription('test', Subscription::DEFAULT_GROUP, RunMode::FromBeginning, Status::Active),
        ]);

        $messageLoader = $this->createMock(MessageLoader::class);
        $messageLoader->expects($this->once())->method('load')->with(null)->willReturn(
            new Stream([1 => new Message(new ProfileVisited(ProfileId::fromString('test')))]),
        );

        $engine = new DefaultSubscriptionEngine(
            $messageLoader,
            $store,
            new MetadataSubscriberAccessorRepository([$subscriber]),
            argumentResolvers: [$resolver],
        );

        $result = $engine->execute(new Run());

        self::assertSame([], $result->errors);
        self::assertSame($resolver->value, $subscriber->custom);
    }
}
