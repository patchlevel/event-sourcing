<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\HeaderNotFound;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\CreateProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Cause::class)]
#[CoversClass(CausationHeader::class)]
#[CoversClass(CorrelationHeader::class)]
final class CauseTest extends TestCase
{
    public function testExternalIsTheRootOfAFlow(): void
    {
        $cause = Cause::external('k', 'POST app_order_place');

        self::assertSame('k', $cause->correlationId);
        self::assertSame('k', $cause->id);
        self::assertSame(CauseType::External, $cause->type);
        self::assertSame('POST app_order_place', $cause->name);
        self::assertNull($cause->handler);
        self::assertNull($cause->parent);
        self::assertEquals(new CorrelationHeader('k'), $cause->correlationHeader());
        self::assertEquals(
            new CausationHeader('k', CauseType::External, 'POST app_order_place'),
            $cause->causationHeader(),
        );
    }

    public function testCommandWithoutParentIsTheRootOfAFlow(): void
    {
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $cause = Cause::command($command, 'c1');

        self::assertSame('c1', $cause->correlationId);
        self::assertSame('c1', $cause->id);
        self::assertSame(CauseType::Command, $cause->type);
        self::assertSame(CreateProfile::class, $cause->name);
        self::assertNull($cause->handler);
        self::assertNull($cause->parent);
        self::assertEquals(
            new CausationHeader('c1', CauseType::Command, CreateProfile::class),
            $cause->causationHeader(),
        );
    }

    public function testCommandBelongsToTheFlowOfItsParent(): void
    {
        $parent = Cause::external('k', 'request');
        $cause = Cause::command(new CreateProfile(ProfileId::fromString('1'), 'name'), 'c1', $parent);

        self::assertSame('k', $cause->correlationId);
        self::assertSame('c1', $cause->id);
        self::assertSame($parent, $cause->parent);
        self::assertEquals(new CorrelationHeader('k'), $cause->correlationHeader());
        self::assertEquals(
            new CausationHeader(
                'c1',
                CauseType::Command,
                CreateProfile::class,
                null,
                new CausationHeader('k', CauseType::External, 'request'),
            ),
            $cause->causationHeader(),
        );
    }

    public function testIsForTheSameCommandObjectOnly(): void
    {
        $command = new CreateProfile(ProfileId::fromString('1'), 'name');
        $cause = Cause::command($command, 'c1');

        self::assertTrue($cause->isFor($command));
        self::assertFalse($cause->isFor(new CreateProfile(ProfileId::fromString('1'), 'name')));
        self::assertFalse(Cause::external('k', 'request')->isFor($command));
    }

    public function testEventTakesTheCorrelationOfItsHeaders(): void
    {
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new EventIdHeader('e1'))
            ->withHeader(new CorrelationHeader('k'))
            ->withHeader(new CausationHeader('c1', CauseType::Command, CreateProfile::class));

        $cause = Cause::event($message, 'mailer');

        self::assertSame('k', $cause->correlationId);
        self::assertSame('e1', $cause->id);
        self::assertSame(CauseType::Event, $cause->type);
        self::assertNull($cause->name);
        self::assertSame('mailer', $cause->handler);
        self::assertNull($cause->parent);
        self::assertEquals(new CausationHeader('e1', CauseType::Event, null, 'mailer'), $cause->causationHeader());
    }

    public function testEventWithoutCorrelationIsTheRootOfAFlow(): void
    {
        $message = Message::create(new ProfileVisited(ProfileId::fromString('1')))
            ->withHeader(new EventIdHeader('e1'));

        $cause = Cause::event($message, 'mailer');

        self::assertSame('e1', $cause->correlationId);
        self::assertSame('e1', $cause->id);
    }

    public function testEventNeedsAnId(): void
    {
        $this->expectException(HeaderNotFound::class);

        Cause::event(Message::create(new ProfileVisited(ProfileId::fromString('1'))), 'mailer');
    }

    public function testFromHeadersRestoresTheChain(): void
    {
        $causation = new CausationHeader(
            'c2',
            CauseType::Command,
            CreateProfile::class,
            null,
            new CausationHeader('e1', CauseType::Event, null, 'mailer'),
        );

        $cause = Cause::fromHeaders(new CorrelationHeader('k'), $causation);

        self::assertSame('k', $cause->correlationId);
        self::assertSame('c2', $cause->id);
        self::assertSame(CauseType::Command, $cause->type);
        self::assertSame(CreateProfile::class, $cause->name);
        self::assertNull($cause->handler);
        self::assertSame('k', $cause->parent?->correlationId);
        self::assertSame('e1', $cause->parent->id);
        self::assertSame(CauseType::Event, $cause->parent->type);
        self::assertSame('mailer', $cause->parent->handler);
        self::assertNull($cause->parent->parent);
        self::assertEquals($causation, $cause->causationHeader());
        self::assertFalse($cause->isFor(new CreateProfile(ProfileId::fromString('1'), 'name')));
    }

    public function testHeadersCanBeSerialized(): void
    {
        $serializer = DefaultHeadersSerializer::createDefault();

        $headers = [
            new CorrelationHeader('k'),
            new CausationHeader(
                'c2',
                CauseType::Command,
                CreateProfile::class,
                null,
                new CausationHeader(
                    'c1',
                    CauseType::Command,
                    CreateProfile::class,
                    null,
                    new CausationHeader('e1', CauseType::Event, null, 'mailer'),
                ),
            ),
        ];

        $serialized = $serializer->serialize($headers);

        self::assertSame(
            '{"correlation":{"id":"k"},"causation":{"id":"c2","type":"command","name":"Patchlevel\\\\EventSourcing\\\\Tests\\\\Unit\\\\Fixture\\\\CreateProfile","handler":null,"parent":{"id":"c1","type":"command","name":"Patchlevel\\\\EventSourcing\\\\Tests\\\\Unit\\\\Fixture\\\\CreateProfile","handler":null,"parent":{"id":"e1","type":"event","name":null,"handler":"mailer","parent":null}}}}',
            $serialized,
        );
        self::assertEquals($headers, $serializer->deserialize($serialized));
    }
}
