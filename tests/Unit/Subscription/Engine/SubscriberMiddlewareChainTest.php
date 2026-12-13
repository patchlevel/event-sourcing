<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use ArrayObject;
use Closure;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadata;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddlewareChain;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SubscriberMiddlewareChain::class)]
final class SubscriberMiddlewareChainTest extends TestCase
{
    public function testIsEmptyWithoutMiddlewares(): void
    {
        self::assertTrue((new SubscriberMiddlewareChain())->isEmpty());
    }

    public function testIsNotEmptyWithMiddlewares(): void
    {
        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->never())->method('handle');

        self::assertFalse((new SubscriberMiddlewareChain([$middleware]))->isEmpty());
    }

    public function testRunCallsTheSubscriberWithoutMiddlewares(): void
    {
        $called = 0;

        $chain = new SubscriberMiddlewareChain();
        $chain->run(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('test'),
                new SubscriberMetadata('test'),
            ),
            static function () use (&$called): void {
                $called++;
            },
        );

        self::assertSame(1, $called);
    }

    public function testRunPassesTheCallToTheMiddleware(): void
    {
        $call = new SubscriberCall(
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
            new Subscription('test'),
            new SubscriberMetadata('test'),
        );

        $called = 0;
        $subscriber = static function () use (&$called): void {
            $called++;
        };

        $middleware = $this->createMock(SubscriberMiddleware::class);
        $middleware->expects($this->once())->method('handle')->with($call, $subscriber);

        $chain = new SubscriberMiddlewareChain([$middleware]);
        $chain->run($call, $subscriber);

        self::assertSame(0, $called, 'the middleware decides whether the subscriber is called');
    }

    public function testFirstMiddlewareIsTheOutermost(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();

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

        // the keys of an iterator are ignored
        $chain = new SubscriberMiddlewareChain((static function () use ($outer, $inner) {
            yield 'key' => $outer;
            yield 'key' => $inner;
        })());

        $chain->run(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('test'),
                new SubscriberMetadata('test'),
            ),
            static function () use ($log): void {
                $log[] = 'subscriber';
            },
        );

        self::assertSame(
            ['outer before', 'inner before', 'subscriber', 'inner after', 'outer after'],
            $log->getArrayCopy(),
        );
    }
}
