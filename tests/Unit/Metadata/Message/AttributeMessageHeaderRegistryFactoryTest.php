<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Metadata\Message;

use Patchlevel\EventSourcing\Attribute\Header;
use Patchlevel\EventSourcing\Metadata\ChainClassLocator;
use Patchlevel\EventSourcing\Metadata\FilesystemClassLocator;
use Patchlevel\EventSourcing\Metadata\InMemoryClassLocator;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Message\ClassIsNotAHeader;
use Patchlevel\EventSourcing\Metadata\Message\HeaderAlreadyInRegistry;
use Patchlevel\EventSourcing\Store\ArchivedHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Header\StreamStoreHeaderLocator;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Header\BazHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Header\FooHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\AliasUsedAsInternalName\ArchivedHeader as AliasUsedAsInternalNameArchivedHeader;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\AliasUsedAsName\ApplicationHeader as AliasUsedAsNameApplicationHeader;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\AliasUsedAsName\TenantHeader as AliasUsedAsNameTenantHeader;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\DuplicateAlias\ApplicationHeader as DuplicateAliasApplicationHeader;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\DuplicateAlias\TenantHeader as DuplicateAliasTenantHeader;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\DuplicateFooHeader;
use Patchlevel\EventSourcing\Tests\Unit\Metadata\Message\Fixture\StreamNameCollisionHeader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AttributeMessageHeaderRegistryFactory::class)]
final class AttributeMessageHeaderRegistryFactoryTest extends TestCase
{
    public function testCreateFromFilesystem(): void
    {
        $registry = (new AttributeMessageHeaderRegistryFactory())->create(
            new FilesystemClassLocator([__DIR__ . '/../../Fixture'], Header::class),
        );

        self::assertSame(
            [
                'baz' => BazHeader::class,
                'foo' => FooHeader::class,
                'legacyFoo' => FooHeader::class,
            ],
            $registry->headerClasses(),
        );
        self::assertSame('foo', $registry->headerName(FooHeader::class));
    }

    public function testNoHeadersAreRegisteredImplicitly(): void
    {
        $registry = (new AttributeMessageHeaderRegistryFactory())->create(new InMemoryClassLocator([]));

        self::assertSame([], $registry->headerClasses());
    }

    public function testSameClassLocatedTwice(): void
    {
        $registry = (new AttributeMessageHeaderRegistryFactory())->create(
            new InMemoryClassLocator([FooHeader::class, StreamNameHeader::class, FooHeader::class]),
        );

        self::assertSame(
            [
                'foo' => FooHeader::class,
                'streamName' => StreamNameHeader::class,
                'legacyFoo' => FooHeader::class,
            ],
            $registry->headerClasses(),
        );
    }

    public function testClassIsNotAHeader(): void
    {
        $this->expectException(ClassIsNotAHeader::class);

        (new AttributeMessageHeaderRegistryFactory())->create(new InMemoryClassLocator([ProfileCreated::class]));
    }

    public function testDuplicateHeaderName(): void
    {
        $this->expectException(HeaderAlreadyInRegistry::class);
        $this->expectExceptionMessage(
            'The header name "foo" is already used by "' . FooHeader::class . '" and cannot be used by "' . DuplicateFooHeader::class . '".',
        );

        (new AttributeMessageHeaderRegistryFactory())->create(
            new InMemoryClassLocator([FooHeader::class, DuplicateFooHeader::class]),
        );
    }

    public function testDuplicateHeaderNameAcrossLocators(): void
    {
        $this->expectException(HeaderAlreadyInRegistry::class);
        $this->expectExceptionMessage(
            'The header name "streamName" is already used by "' . StreamNameHeader::class . '" and cannot be used by "' . StreamNameCollisionHeader::class . '".',
        );

        (new AttributeMessageHeaderRegistryFactory())->create(
            new ChainClassLocator([
                new StreamStoreHeaderLocator(),
                new InMemoryClassLocator([StreamNameCollisionHeader::class]),
            ]),
        );
    }

    public function testDuplicateAlias(): void
    {
        $this->expectException(HeaderAlreadyInRegistry::class);
        $this->expectExceptionMessage(
            'The header name "legacy" is already used by "' . DuplicateAliasApplicationHeader::class . '" and cannot be used by "' . DuplicateAliasTenantHeader::class . '".',
        );

        (new AttributeMessageHeaderRegistryFactory())->create(
            new InMemoryClassLocator([DuplicateAliasApplicationHeader::class, DuplicateAliasTenantHeader::class]),
        );
    }

    public function testAliasUsedAsHeaderName(): void
    {
        $this->expectException(HeaderAlreadyInRegistry::class);
        $this->expectExceptionMessage(
            'The header name "application" is already used by "' . AliasUsedAsNameApplicationHeader::class . '" and cannot be used by "' . AliasUsedAsNameTenantHeader::class . '".',
        );

        (new AttributeMessageHeaderRegistryFactory())->create(
            new InMemoryClassLocator([AliasUsedAsNameTenantHeader::class, AliasUsedAsNameApplicationHeader::class]),
        );
    }

    public function testAliasUsedAsHeaderNameAcrossLocators(): void
    {
        $this->expectException(HeaderAlreadyInRegistry::class);
        $this->expectExceptionMessage(
            'The header name "archived" is already used by "' . ArchivedHeader::class . '" and cannot be used by "' . AliasUsedAsInternalNameArchivedHeader::class . '".',
        );

        (new AttributeMessageHeaderRegistryFactory())->create(
            new ChainClassLocator([
                new StreamStoreHeaderLocator(),
                new InMemoryClassLocator([AliasUsedAsInternalNameArchivedHeader::class]),
            ]),
        );
    }
}
