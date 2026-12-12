<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\CausationConsumer;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CausationConsumer::class)]
final class CausationConsumerTest extends TestCase
{
    public function testTheEventIsTheCauseWhileItIsConsumed(): void
    {
        $context = new CausationContext();

        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new EventIdHeader('e1'))
            ->withHeader(new CorrelationHeader('k'));

        $current = null;

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message)->willReturnCallback(
            static function () use ($context, &$current): void {
                $current = $context->current();
            },
        );

        $consumer = new CausationConsumer($inner, $context);
        $consumer->consume($message);

        self::assertInstanceOf(Cause::class, $current);
        self::assertSame('e1', $current->id);
        self::assertSame('k', $current->correlationId);
        self::assertSame(CauseType::Event, $current->type);
        self::assertSame('event_bus', $current->handler);
        self::assertNull($context->current());
    }

    public function testAMessageWithoutAnIdIsNoCause(): void
    {
        $context = new CausationContext();
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')));

        $called = 0;
        $current = null;

        $inner = $this->createMock(Consumer::class);
        $inner->expects($this->once())->method('consume')->with($message)->willReturnCallback(
            static function () use ($context, &$current, &$called): void {
                $called++;
                $current = $context->current();
            },
        );

        $consumer = new CausationConsumer($inner, $context);
        $consumer->consume($message);

        self::assertSame(1, $called);
        self::assertNull($current);
    }
}
