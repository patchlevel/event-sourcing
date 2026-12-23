<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\CausationDecorator;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\CreateProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CausationDecorator::class)]
final class CausationDecoratorTest extends TestCase
{
    public function testAddsAnEventIdAndTheCause(): void
    {
        $context = new CausationContext();
        $decorator = new CausationDecorator($context);

        $event = new ProfileVisited(ProfileId::fromString('1'));
        $streamName = new StreamNameHeader('stream');
        $cause = Cause::command(
            new CreateProfile(ProfileId::fromString('1'), 'name'),
            'c1',
            Cause::external('k', 'request'),
        );

        $message = $context->run(
            $cause,
            static fn (): Message => $decorator(Message::create($event)->withHeader($streamName)),
        );

        $eventId = $message->header(EventIdHeader::class)->eventId;

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $eventId,
        );
        self::assertSame($event, $message->event());
        self::assertEquals(
            [
                $streamName,
                new EventIdHeader($eventId),
                new CorrelationHeader('k'),
                new CausationHeader(
                    'c1',
                    CauseType::Command,
                    CreateProfile::class,
                    null,
                    new CausationHeader('k', CauseType::External, 'request'),
                ),
            ],
            $message->headers(),
        );
    }

    public function testWithoutACauseOnlyTheEventIdIsAdded(): void
    {
        $decorator = new CausationDecorator(new CausationContext());

        $message = $decorator(Message::create(new ProfileVisited(ProfileId::fromString('1'))));

        self::assertCount(1, $message->headers());
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $message->header(EventIdHeader::class)->eventId,
        );
    }

    public function testKeepsTheEventIdOfTheMessage(): void
    {
        $decorator = new CausationDecorator(new CausationContext());
        $eventId = new EventIdHeader('given');

        $message = $decorator(Message::create(new ProfileVisited(ProfileId::fromString('1')))->withHeader($eventId));

        self::assertSame([$eventId], $message->headers());
    }

    public function testEveryEventGetsItsOwnId(): void
    {
        $decorator = new CausationDecorator(new CausationContext());

        $first = $decorator(Message::create(new ProfileVisited(ProfileId::fromString('1'))));
        $second = $decorator(Message::create(new ProfileVisited(ProfileId::fromString('1'))));

        self::assertNotSame(
            $first->header(EventIdHeader::class)->eventId,
            $second->header(EventIdHeader::class)->eventId,
        );
    }
}
