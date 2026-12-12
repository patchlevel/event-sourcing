<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Message\Decorator;

use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Context\IdGenerator;
use Patchlevel\EventSourcing\Message\Decorator\ContextDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Header\TagsHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContextDecorator::class)]
final class ContextDecoratorTest extends TestCase
{
    public function testAddsAnEventIdAndTheContext(): void
    {
        $event = new ProfileVisited(ProfileId::fromString('1'));
        $streamName = new StreamNameHeader('stream');
        $tags = new TagsHeader(['tag']);

        $propagator = $this->createMock(ContextPropagator::class);
        $propagator->expects($this->once())->method('inject')->with()->willReturn([$tags]);

        $idGenerator = $this->createMock(IdGenerator::class);
        $idGenerator->expects($this->once())->method('generate')->with()->willReturn('e1');

        $decorator = new ContextDecorator($propagator, $idGenerator);
        $message = $decorator(Message::create($event)->withHeader($streamName));

        self::assertSame($event, $message->event());
        self::assertEquals([$streamName, new EventIdHeader('e1'), $tags], $message->headers());
    }

    public function testKeepsTheEventIdOfTheMessage(): void
    {
        $eventId = new EventIdHeader('given');

        $propagator = $this->createMock(ContextPropagator::class);
        $propagator->expects($this->once())->method('inject')->with()->willReturn([]);

        $idGenerator = $this->createMock(IdGenerator::class);
        $idGenerator->expects($this->never())->method('generate');

        $decorator = new ContextDecorator($propagator, $idGenerator);
        $message = $decorator(Message::create(new ProfileVisited(ProfileId::fromString('1')))->withHeader($eventId));

        self::assertSame([$eventId], $message->headers());
    }

    public function testEventsGetAUuidByDefault(): void
    {
        $propagator = $this->createMock(ContextPropagator::class);
        $propagator->expects($this->once())->method('inject')->with()->willReturn([]);

        $decorator = new ContextDecorator($propagator);
        $message = $decorator(Message::create(new ProfileVisited(ProfileId::fromString('1'))));

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', $message->header(EventIdHeader::class)->eventId);
    }
}
