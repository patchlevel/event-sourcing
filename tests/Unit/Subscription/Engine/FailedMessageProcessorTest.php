<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use Closure;
use Patchlevel\EventSourcing\Attribute\OnFailed;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Subscription\Engine\FailedMessageProcessor;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCallType;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddlewareChain;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionManager;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use Patchlevel\EventSourcing\Tests\Unit\Subscription\DummySubscriptionStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[CoversClass(FailedMessageProcessor::class)]
final class FailedMessageProcessorTest extends TestCase
{
    public function testFailedMethodIsCalledThroughTheMiddleware(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public Throwable|null $throwable = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
            }

            #[OnFailed]
            public function onFailed(Message $message, Throwable $throwable): void
            {
                $this->throwable = $throwable;
            }
        };

        $middleware = new class implements SubscriberMiddleware {
            public SubscriberCall|null $call = null;
            public bool $closed = false;

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->call = $call;
                $next();
                $this->closed = true;
            }
        };

        $exception = new RuntimeException('ERROR');
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));
        $subscription = new Subscription('test', status: Status::Active, position: 4);

        $processor = new FailedMessageProcessor(
            new SubscriptionManager(new DummySubscriptionStore([$subscription])),
            new MetadataSubscriberAccessorRepository([$subscriber]),
            null,
            new SubscriberMiddlewareChain([$middleware]),
        );

        $processor->process($subscription, $exception, $message, 5);

        self::assertSame($exception, $subscriber->throwable);
        self::assertTrue($middleware->closed);
        self::assertNotNull($middleware->call);
        self::assertSame($message, $middleware->call->message);
        self::assertSame($subscription, $middleware->call->subscription);
        self::assertSame('test', $middleware->call->metadata->id);
        self::assertSame(SubscriberCallType::Failed, $middleware->call->type);
        self::assertSame($exception, $middleware->call->throwable);
        self::assertSame(Status::Active, $subscription->status());
        self::assertSame(5, $subscription->position());
    }

    public function testSubscriptionMovesOnWhenTheMiddlewareSkipsTheFailedMethod(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $called = false;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
            }

            #[OnFailed]
            public function onFailed(Message $message, Throwable $throwable): void
            {
                $this->called = true;
            }
        };

        $middleware = new class implements SubscriberMiddleware {
            public function handle(SubscriberCall $call, Closure $next): void
            {
            }
        };

        $subscription = new Subscription('test', status: Status::Active, position: 4);

        $processor = new FailedMessageProcessor(
            new SubscriptionManager(new DummySubscriptionStore([$subscription])),
            new MetadataSubscriberAccessorRepository([$subscriber]),
            null,
            new SubscriberMiddlewareChain([$middleware]),
        );

        $processor->process(
            $subscription,
            new RuntimeException('ERROR'),
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
            5,
        );

        self::assertFalse($subscriber->called);
        self::assertSame(Status::Active, $subscription->status());
        self::assertSame(5, $subscription->position());
    }

    public function testSubscriptionFailsWhenTheMiddlewareThrows(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            public bool $called = false;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
            }

            #[OnFailed]
            public function onFailed(Message $message, Throwable $throwable): void
            {
                $this->called = true;
            }
        };

        $middleware = new class implements SubscriberMiddleware {
            public function handle(SubscriberCall $call, Closure $next): void
            {
                throw new RuntimeException('middleware failed');
            }
        };

        $subscription = new Subscription('test', status: Status::Active, position: 4);

        $processor = new FailedMessageProcessor(
            new SubscriptionManager(new DummySubscriptionStore([$subscription])),
            new MetadataSubscriberAccessorRepository([$subscriber]),
            null,
            new SubscriberMiddlewareChain([$middleware]),
        );

        $processor->process(
            $subscription,
            new RuntimeException('ERROR'),
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
            5,
        );

        self::assertFalse($subscriber->called);
        self::assertSame(Status::Failed, $subscription->status());
        self::assertSame('ERROR', $subscription->subscriptionError()?->errorMessage);
        self::assertSame(4, $subscription->position());
    }

    public function testMiddlewareIsNotCalledWithoutFailedMethod(): void
    {
        $subscriber = new #[Subscriber('test', RunMode::FromBeginning)]
        class {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
            }
        };

        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->never())->method('handle');

        $subscription = new Subscription('test', status: Status::Active, position: 4);

        $processor = new FailedMessageProcessor(
            new SubscriptionManager(new DummySubscriptionStore([$subscription])),
            new MetadataSubscriberAccessorRepository([$subscriber]),
            null,
            new SubscriberMiddlewareChain([$middleware]),
        );

        $processor->process(
            $subscription,
            new RuntimeException('ERROR'),
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
            5,
        );

        self::assertSame(Status::Failed, $subscription->status());
    }
}
