<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Cleanup\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Index;
use Doctrine\Persistence\ConnectionRegistry;
use Patchlevel\EventSourcing\Subscription\Cleanup\CleanupTaskNotSupported;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\ConnectionNameNotSupported;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DbalCleanupTaskHandler;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropIndexTask;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropTableTask;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\UnexpectedConnectionType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(DbalCleanupTaskHandler::class)]
final class DbalCleanupTaskHandlerTest extends TestCase
{
    public function testNoSupport(): void
    {
        $handler = new DbalCleanupTaskHandler(
            $this->createMock(Connection::class),
        );

        self::assertFalse($handler->supports(new stdClass()));
    }

    public function testSupports(): void
    {
        $handler = new DbalCleanupTaskHandler(
            $this->createMock(Connection::class),
        );

        self::assertTrue($handler->supports(new DropTableTask('test')));
        self::assertTrue($handler->supports(new DropIndexTask('test', 'test')));
    }

    public function testHandleNoSupportedTask(): void
    {
        $handler = new DbalCleanupTaskHandler(
            $this->createMock(Connection::class),
        );

        $this->expectException(CleanupTaskNotSupported::class);

        $handler(new stdClass());
    }

    public function testHandleDropTable(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['test'])->willReturn(true);
        $schemaManager->expects($this->once())->method('dropTable')->with('test');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropTableTask('test'));
    }

    public function testHandleDropTableIfNotExists(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['test'])->willReturn(false);
        $schemaManager->expects($this->never())->method('dropTable');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropTableTask('test'));
    }

    public function testHandleDropIndex(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['bar'])->willReturn(true);
        $schemaManager
            ->expects($this->once())
            ->method('introspectTableIndexesByUnquotedName')
            ->with('bar')
            ->willReturn([new Index('foo', ['id'])]);
        $schemaManager->expects($this->once())->method('dropIndex')->with('foo', 'bar');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropIndexTask('foo', 'bar'));
    }

    public function testHandleDropIndexIfTableNotExists(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['bar'])->willReturn(false);
        $schemaManager->expects($this->never())->method('introspectTableIndexesByUnquotedName');
        $schemaManager->expects($this->never())->method('dropIndex');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropIndexTask('foo', 'bar'));
    }

    public function testHandleDropIndexIfIndexNotExists(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['bar'])->willReturn(true);
        $schemaManager
            ->expects($this->once())
            ->method('introspectTableIndexesByUnquotedName')
            ->with('bar')
            ->willReturn([new Index('baz', ['id'])]);
        $schemaManager->expects($this->never())->method('dropIndex');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropIndexTask('foo', 'bar'));
    }

    public function testHandleWithConnectionRegistry(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['test'])->willReturn(true);
        $schemaManager->expects($this->once())->method('dropTable')->with('test');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->willReturn($schemaManager);

        $registry = $this->createMock(ConnectionRegistry::class);
        $registry
            ->expects($this->once())
            ->method('getConnection')
            ->with('foo')
            ->willReturn($connection);

        $handler = new DbalCleanupTaskHandler($registry);

        $handler(new DropTableTask('test', 'foo'));
    }

    public function testHandleWithConnectionRegistryAndUnexpectedType(): void
    {
        $registry = $this->createMock(ConnectionRegistry::class);
        $registry
            ->expects($this->once())
            ->method('getConnection')
            ->with('foo')
            ->willReturn(new stdClass());

        $handler = new DbalCleanupTaskHandler($registry);

        $this->expectException(UnexpectedConnectionType::class);
        $handler(new DropTableTask('test', 'foo'));
    }

    public function testHandleWithConnectionAndConnectionNameNotSupported(): void
    {
        $connection = $this->createMock(Connection::class);
        $handler = new DbalCleanupTaskHandler($connection);

        $this->expectException(ConnectionNameNotSupported::class);
        $handler(new DropTableTask('test', 'foo'));
    }

    public function testHandleDropIndexIgnoresCase(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['bar'])->willReturn(true);
        $schemaManager
            ->expects($this->once())
            ->method('introspectTableIndexesByUnquotedName')
            ->with('bar')
            ->willReturn([new Index('Idx_Foo', ['id'])]);
        $schemaManager->expects($this->once())->method('dropIndex')->with('Idx_Foo', 'bar');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->with()
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropIndexTask('IDX_foo', 'bar'));
    }

    public function testHandleDropIndexDropsOnlyTheFirstMatch(): void
    {
        $schemaManager = $this->createMock(AbstractSchemaManager::class);
        $schemaManager->expects($this->once())->method('tablesExist')->with(['bar'])->willReturn(true);
        $schemaManager
            ->expects($this->once())
            ->method('introspectTableIndexesByUnquotedName')
            ->with('bar')
            ->willReturn([new Index('foo', ['id']), new Index('FOO', ['id'])]);
        $schemaManager->expects($this->once())->method('dropIndex')->with('foo', 'bar');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('createSchemaManager')
            ->with()
            ->willReturn($schemaManager);

        $handler = new DbalCleanupTaskHandler($connection);

        $handler(new DropIndexTask('foo', 'bar'));
    }
}
