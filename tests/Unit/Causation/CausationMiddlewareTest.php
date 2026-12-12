<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\CausationMiddleware;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadata;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CausationMiddleware::class)]
final class CausationMiddlewareTest extends TestCase
{
    public function testTheEventIsTheCauseWhileTheSubscriberIsCalled(): void
    {
        $context = new CausationContext();
        $middleware = new CausationMiddleware($context);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new EventIdHeader('e1'))
            ->withHeader(new CorrelationHeader('k'));

        $current = null;

        // the cause of the process that recorded the event is still open if the subscriber runs in the same process
        $scope = $context->enter(Cause::external('other', 'request'));

        $middleware->handle(
            new SubscriberCall($message, new Subscription('mailer'), new SubscriberMetadata('mailer')),
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        self::assertInstanceOf(Cause::class, $current);
        self::assertSame('e1', $current->id);
        self::assertSame('k', $current->correlationId);
        self::assertSame(CauseType::Event, $current->type);
        self::assertSame('mailer', $current->handler);
        self::assertNull($current->parent);
        self::assertSame('other', $context->current()?->id);

        $scope->close();
    }

    public function testThePartitionsOfASubscriberAreTheSameHandler(): void
    {
        $context = new CausationContext();
        $middleware = new CausationMiddleware($context);

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new EventIdHeader('e1'));

        $current = null;

        $middleware->handle(
            new SubscriberCall(
                $message,
                Subscription::partition(new Subscription('mailer'), 'tenant', 0),
                new SubscriberMetadata('mailer'),
            ),
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        self::assertInstanceOf(Cause::class, $current);
        self::assertSame('mailer', $current->handler);
    }

    public function testAMessageWithoutAnIdIsNoCause(): void
    {
        $context = new CausationContext();
        $middleware = new CausationMiddleware($context);

        $called = 0;
        $current = null;

        $middleware->handle(
            new SubscriberCall(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
                new Subscription('mailer'),
                new SubscriberMetadata('mailer'),
            ),
            static function () use ($context, &$current, &$called): void {
                $called++;
                $current = $context->current();
            },
        );

        self::assertSame(1, $called);
        self::assertNull($current);
    }
}
