<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Message\Serializer;

use DateTimeImmutable;
use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Message\MissingHeaders;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Message\Serializer\InvalidArgument;
use Patchlevel\EventSourcing\Metadata\FilesystemClassLocator;
use Patchlevel\EventSourcing\Metadata\InMemoryClassLocator;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Message\HeaderNameNotRegistered;
use Patchlevel\EventSourcing\Serializer\Encoder\JsonEncoder;
use Patchlevel\EventSourcing\Store\ArchivedHeader;
use Patchlevel\EventSourcing\Store\Header\PlayheadHeader;
use Patchlevel\EventSourcing\Store\Header\RecordedOnHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Header\FooHeader;
use Patchlevel\Hydrator\CoreExtension;
use Patchlevel\Hydrator\Extension\Upcast\CallbackUpcaster;
use Patchlevel\Hydrator\Extension\Upcast\UpcastExtension;
use Patchlevel\Hydrator\StackHydrator;
use Patchlevel\Hydrator\StackHydratorBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DefaultHeadersSerializer::class)]
final class DefaultHeadersSerializerTest extends TestCase
{
    public function testSerialize(): void
    {
        $serializer = DefaultHeadersSerializer::createFromPaths([
            __DIR__ . '/../../Fixture',
        ]);

        $content = $serializer->serialize([
            new StreamNameHeader('profile-1'),
            new PlayheadHeader(1),
            new RecordedOnHeader(new DateTimeImmutable('2020-01-01T20:00:00.000000+0100')),
            new ArchivedHeader(),
        ]);

        self::assertEquals(
            '{"streamName":{"streamName":"profile-1"},"playhead":{"playhead":1},"recordedOn":{"recordedOn":"2020-01-01T20:00:00+01:00"},"archived":[]}',
            $content,
        );
    }

    public function testDeserialize(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
            ),
            new StackHydrator(),
            new JsonEncoder(),
        );

        $deserializedMessage = $serializer->deserialize('{"streamName":{"streamName":"profile-1"},"playhead":{"playhead":1},"recordedOn":{"recordedOn":"2020-01-01T20:00:00+01:00"},"archived":[]}');

        self::assertEquals(
            [
                new StreamNameHeader('profile-1'),
                new PlayheadHeader(1),
                new RecordedOnHeader(new DateTimeImmutable('2020-01-01T20:00:00.000000+0100')),
                new ArchivedHeader(),
            ],
            $deserializedMessage,
        );
    }

    public function testDeserializeUnknownHeadersAsMissingHeaders(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
            ),
            new StackHydrator(),
            new JsonEncoder(),
            ['removed', 'alsoRemoved'],
        );

        $deserializedMessage = $serializer->deserialize('{"streamName":{"streamName":"profile-1"},"removed":{"foo":"bar"},"alsoRemoved":{"baz":1}}');

        self::assertEquals(
            [
                new StreamNameHeader('profile-1'),
                new MissingHeaders([
                    'removed' => ['foo' => 'bar'],
                    'alsoRemoved' => ['baz' => 1],
                ]),
            ],
            $deserializedMessage,
        );
    }

    public function testDeserializeUnknownHeaderNotConfiguredCrashes(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
            ),
            new StackHydrator(),
            new JsonEncoder(),
            ['removed'],
        );

        $this->expectException(HeaderNameNotRegistered::class);

        $serializer->deserialize('{"streamName":{"streamName":"profile-1"},"removed":{"foo":"bar"},"notListed":{"baz":1}}');
    }

    public function testDeserializeWildcardHandlesAllUnknownHeaders(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
            ),
            new StackHydrator(),
            new JsonEncoder(),
            ['*'],
        );

        $deserializedMessage = $serializer->deserialize('{"streamName":{"streamName":"profile-1"},"removed":{"foo":"bar"},"alsoRemoved":{"baz":1}}');

        self::assertEquals(
            [
                new StreamNameHeader('profile-1'),
                new MissingHeaders([
                    'removed' => ['foo' => 'bar'],
                    'alsoRemoved' => ['baz' => 1],
                ]),
            ],
            $deserializedMessage,
        );
    }

    public function testSerializeMissingHeadersRoundTrip(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
            ),
            new StackHydrator(),
            new JsonEncoder(),
        );

        $content = $serializer->serialize([
            new StreamNameHeader('profile-1'),
            new MissingHeaders([
                'removed' => ['foo' => 'bar'],
                'alsoRemoved' => ['baz' => 1],
            ]),
        ]);

        self::assertEquals(
            '{"streamName":{"streamName":"profile-1"},"removed":{"foo":"bar"},"alsoRemoved":{"baz":1}}',
            $content,
        );
    }

    public function testDeserializeWithInvalidHeaderPayload(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
            ),
            new StackHydrator(),
            new JsonEncoder(),
        );

        $this->expectException(InvalidArgument::class);
        $this->expectExceptionMessage('header payload must be an array');

        $serializer->deserialize('{"streamName":"profile-1"}');
    }

    public function testCreateFromLocator(): void
    {
        $serializer = DefaultHeadersSerializer::createFromLocator(
            new InMemoryClassLocator([FooHeader::class]),
        );

        $content = $serializer->serialize([
            new StreamNameHeader('profile-1'),
            new FooHeader('bar'),
        ]);

        self::assertSame('{"streamName":{"streamName":"profile-1"},"foo":{"data":"bar"}}', $content);
        self::assertEquals(
            [
                new StreamNameHeader('profile-1'),
                new FooHeader('bar'),
            ],
            $serializer->deserialize($content),
        );
    }

    public function testCreateDefault(): void
    {
        $serializer = DefaultHeadersSerializer::createDefault();

        $content = $serializer->serialize([new StreamNameHeader('profile-1')]);

        self::assertEquals('{"streamName":{"streamName":"profile-1"}}', $content);
        self::assertEquals([new StreamNameHeader('profile-1')], $serializer->deserialize($content));
    }

    public function testDeserializeWithCustomHydrator(): void
    {
        $hydrator = (new StackHydratorBuilder())
            ->useExtension(new CoreExtension())
            ->useExtension(new UpcastExtension([
                CallbackUpcaster::forClass(
                    StreamNameHeader::class,
                    static function (array $data): array {
                        self::assertIsString($data['id']);

                        return ['streamName' => 'profile-' . $data['id']];
                    },
                ),
            ]))
            ->build();

        $serializer = DefaultHeadersSerializer::createFromPaths(
            [__DIR__ . '/../../Fixture'],
            hydrator: $hydrator,
        );

        self::assertEquals(
            [new StreamNameHeader('profile-1')],
            $serializer->deserialize('{"streamName":{"id":"1"}}'),
        );
    }

    public function testCreateDefaultWithCustomHydrator(): void
    {
        $hydrator = (new StackHydratorBuilder())
            ->useExtension(new CoreExtension())
            ->useExtension(new UpcastExtension([
                CallbackUpcaster::forClass(
                    PlayheadHeader::class,
                    static fn (array $data): array => ['playhead' => 42],
                ),
            ]))
            ->build();

        $serializer = DefaultHeadersSerializer::createDefault($hydrator);

        self::assertEquals(
            [new PlayheadHeader(42)],
            $serializer->deserialize('{"playhead":{"playhead":1}}'),
        );
    }

    public function testDeserializeAliasAndSerializeWithHeaderName(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new InMemoryClassLocator([FooHeader::class]),
            ),
            new StackHydrator(),
            new JsonEncoder(),
        );

        $headers = $serializer->deserialize('{"legacyFoo":{"data":"bar"}}');

        self::assertEquals([new FooHeader('bar')], $headers);
        self::assertSame('{"foo":{"data":"bar"}}', $serializer->serialize($headers));
    }

    public function testSerializeHeaderAfterMissingHeaders(): void
    {
        $serializer = new DefaultHeadersSerializer(
            (new AttributeMessageHeaderRegistryFactory())->create(
                new InMemoryClassLocator([FooHeader::class]),
            ),
            new StackHydrator(),
            new JsonEncoder(),
        );

        $content = $serializer->serialize([
            new MissingHeaders([
                'removed' => ['foo' => 'bar'],
            ]),
            new StreamNameHeader('profile-1'),
        ]);

        self::assertEquals(
            '{"removed":{"foo":"bar"},"streamName":{"streamName":"profile-1"}}',
            $content,
        );
    }
}
