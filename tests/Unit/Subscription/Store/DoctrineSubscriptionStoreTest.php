<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Store;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropTableTask;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Status;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionCriteria;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionNotFound;
use Patchlevel\EventSourcing\Subscription\Store\TransactionCommitNotPossible;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Subscription\SubscriptionError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

use function serialize;

#[CoversClass(DoctrineSubscriptionStore::class)]
final class DoctrineSubscriptionStoreTest extends TestCase
{
    public function testGet(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->with('SELECT * FROM subscriptions WHERE id = :id', ['id' => 'foo'])
            ->willReturn([
                'id' => 'foo',
                'group_name' => 'default',
                'run_mode' => 'from_beginning',
                'position' => 42,
                'status' => 'active',
                'error_message' => null,
                'error_previous_status' => null,
                'error_context' => null,
                'retry_attempt' => 0,
                'last_saved_at' => '2024-01-01 10:00:00',
                'cleanup_tasks' => null,
                'subscriber_id' => 'foo',
                'partition_key' => null,
            ]);

        $store = new DoctrineSubscriptionStore($connection);

        self::assertEquals(
            new Subscription(
                'foo',
                'default',
                RunMode::FromBeginning,
                Status::Active,
                42,
                null,
                0,
                new DateTimeImmutable('2024-01-01 10:00:00'),
            ),
            $store->get('foo'),
        );
    }

    public function testGetWithErrorAndCleanupTasks(): void
    {
        $task = new DropTableTask('projection_table');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->with('SELECT * FROM subscriptions WHERE id = :id', ['id' => 'foo'])
            ->willReturn([
                'id' => 'foo',
                'group_name' => 'default',
                'run_mode' => 'from_beginning',
                'position' => null,
                'status' => 'error',
                'error_message' => 'something went wrong',
                'error_previous_status' => 'active',
                'error_context' => '[]',
                'retry_attempt' => 2,
                'last_saved_at' => '2024-01-01 10:00:00',
                'cleanup_tasks' => serialize([$task]),
                'subscriber_id' => 'foo',
                'partition_key' => null,
            ]);

        $store = new DoctrineSubscriptionStore($connection);

        self::assertEquals(
            new Subscription(
                'foo',
                'default',
                RunMode::FromBeginning,
                Status::Error,
                null,
                new SubscriptionError('something went wrong', Status::Active, []),
                2,
                new DateTimeImmutable('2024-01-01 10:00:00'),
                [$task],
            ),
            $store->get('foo'),
        );
    }

    public function testGetNotFound(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->with('SELECT * FROM subscriptions WHERE id = :id', ['id' => 'foo'])
            ->willReturn(false);

        $store = new DoctrineSubscriptionStore($connection);

        $this->expectException(SubscriptionNotFound::class);

        $store->get('foo');
    }

    public function testFind(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $result = $this->createMock(Result::class);
        $result
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 'foo',
                    'group_name' => 'default',
                    'run_mode' => 'from_beginning',
                    'position' => null,
                    'status' => 'new',
                    'error_message' => null,
                    'error_previous_status' => null,
                    'error_context' => null,
                    'retry_attempt' => 0,
                    'last_saved_at' => '2024-01-01 10:00:00',
                    'cleanup_tasks' => null,
                    'subscriber_id' => 'foo',
                    'partition_key' => null,
                    'has_error_context' => 0,
                    'has_cleanup_tasks' => 0,
                ],
            ]);
        $connection
            ->expects($this->once())
            ->method('executeQuery')
            ->with('SELECT id, group_name, run_mode, position, status, error_message, error_previous_status, retry_attempt, last_saved_at, subscriber_id, partition_key, CASE WHEN error_context IS NULL THEN 0 ELSE 1 END AS has_error_context, CASE WHEN cleanup_tasks IS NULL THEN 0 ELSE 1 END AS has_cleanup_tasks FROM subscriptions ORDER BY id', [], $this->isArray())
            ->willReturn($result);

        $store = new DoctrineSubscriptionStore($connection);

        $subscriptions = $store->find();

        self::assertCount(1, $subscriptions);
        self::assertSame('foo', $subscriptions[0]->id());
    }

    public function testFindWithCriteria(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $result = $this->createMock(Result::class);
        $result
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([]);
        $connection
            ->expects($this->once())
            ->method('executeQuery')
            ->with(
                'SELECT id, group_name, run_mode, position, status, error_message, error_previous_status, retry_attempt, last_saved_at, subscriber_id, partition_key, CASE WHEN error_context IS NULL THEN 0 ELSE 1 END AS has_error_context, CASE WHEN cleanup_tasks IS NULL THEN 0 ELSE 1 END AS has_cleanup_tasks FROM subscriptions WHERE (id IN (:ids) OR subscriber_id IN (:subscriber_ids)) AND (group_name IN (:groups)) AND (status IN (:status)) ORDER BY id',
                [
                    'ids' => ['foo'],
                    'subscriber_ids' => ['foo'],
                    'groups' => ['default'],
                    'status' => ['active'],
                ],
                $this->isArray(),
            )
            ->willReturn($result);

        $store = new DoctrineSubscriptionStore($connection);

        self::assertSame([], $store->find(new SubscriptionCriteria(['foo'], ['default'], [Status::Active])));
    }

    public function testFindPendingPartitions(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $result = $this->createMock(Result::class);
        $result
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([]);
        $connection
            ->expects($this->once())
            ->method('executeQuery')
            ->with(
                'SELECT subscriptions.id, subscriptions.group_name, subscriptions.run_mode, subscriptions.position, subscriptions.status, subscriptions.error_message, subscriptions.error_previous_status, subscriptions.retry_attempt, subscriptions.last_saved_at, subscriptions.subscriber_id, subscriptions.partition_key, CASE WHEN subscriptions.error_context IS NULL THEN 0 ELSE 1 END AS has_error_context, CASE WHEN subscriptions.cleanup_tasks IS NULL THEN 0 ELSE 1 END AS has_cleanup_tasks FROM subscriptions INNER JOIN (SELECT subscription_id, MAX(message_index) AS last_index FROM subscriptions_inbox GROUP BY subscription_id) pending ON pending.subscription_id = subscriptions.id AND pending.last_index > subscriptions.position WHERE (partition_key IS NOT NULL) AND (partition_key IS NOT NULL) ORDER BY subscriptions.id',
                [],
                $this->isArray(),
            )
            ->willReturn($result);

        $store = new DoctrineSubscriptionStore($connection);

        self::assertSame([], $store->find(new SubscriptionCriteria(partitions: true, pendingPartitionsOnly: true)));
    }

    public function testClaim(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $result = $this->createMock(Result::class);
        $result
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 'foo',
                    'group_name' => 'default',
                    'run_mode' => 'from_beginning',
                    'position' => null,
                    'status' => 'active',
                    'error_message' => null,
                    'error_previous_status' => null,
                    'error_context' => null,
                    'retry_attempt' => 0,
                    'last_saved_at' => '2024-01-01 10:00:00',
                    'cleanup_tasks' => null,
                    'subscriber_id' => 'foo',
                    'partition_key' => null,
                ],
            ]);
        $connection
            ->expects($this->once())
            ->method('executeQuery')
            ->with(
                'SELECT * FROM subscriptions WHERE (id IN (:claim_ids)) AND (status IN (:status)) ORDER BY id',
                [
                    'claim_ids' => ['foo'],
                    'status' => ['active'],
                ],
                $this->isArray(),
            )
            ->willReturn($result);

        $store = new DoctrineSubscriptionStore($connection);

        $subscriptions = $store->claim(['foo'], new SubscriptionCriteria(status: [Status::Active]));

        self::assertCount(1, $subscriptions);
        self::assertSame('foo', $subscriptions[0]->id());
    }

    public function testClaimNotFound(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->atLeastOnce())
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $result = $this->createMock(Result::class);
        $result
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([]);
        $connection
            ->expects($this->once())
            ->method('executeQuery')
            ->willReturn($result);

        $store = new DoctrineSubscriptionStore($connection);

        self::assertSame([], $store->claim(['foo'], new SubscriptionCriteria(status: [Status::Active])));
    }

    public function testAdd(): void
    {
        $now = new DateTimeImmutable('2024-01-01 10:00:00');

        $clock = $this->createMock(ClockInterface::class);
        $clock
            ->expects($this->once())
            ->method('now')
            ->willReturn($now);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('insert')
            ->with(
                'subscriptions',
                [
                    'id' => 'foo',
                    'group_name' => 'default',
                    'run_mode' => 'from_beginning',
                    'status' => 'new',
                    'position' => null,
                    'error_message' => null,
                    'error_previous_status' => null,
                    'error_context' => null,
                    'retry_attempt' => 0,
                    'last_saved_at' => $now,
                    'cleanup_tasks' => null,
                    'subscriber_id' => 'foo',
                    'partition_key' => null,
                ],
                ['last_saved_at' => Types::DATETIME_IMMUTABLE],
            );

        $store = new DoctrineSubscriptionStore($connection, $clock);

        $store->add(new Subscription('foo'));
    }

    public function testAddWithError(): void
    {
        $now = new DateTimeImmutable('2024-01-01 10:00:00');

        $clock = $this->createMock(ClockInterface::class);
        $clock
            ->expects($this->once())
            ->method('now')
            ->willReturn($now);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('insert')
            ->with(
                'subscriptions',
                [
                    'id' => 'foo',
                    'group_name' => 'default',
                    'run_mode' => 'from_beginning',
                    'status' => 'error',
                    'position' => null,
                    'error_message' => 'something went wrong',
                    'error_previous_status' => 'active',
                    'error_context' => '[]',
                    'retry_attempt' => 0,
                    'last_saved_at' => $now,
                    'cleanup_tasks' => null,
                    'subscriber_id' => 'foo',
                    'partition_key' => null,
                ],
                ['last_saved_at' => Types::DATETIME_IMMUTABLE],
            );

        $store = new DoctrineSubscriptionStore($connection, $clock);

        $store->add(new Subscription(
            'foo',
            status: Status::Error,
            error: new SubscriptionError('something went wrong', Status::Active, []),
        ));
    }

    public function testUpdate(): void
    {
        $now = new DateTimeImmutable('2024-01-01 10:00:00');

        $clock = $this->createMock(ClockInterface::class);
        $clock
            ->expects($this->once())
            ->method('now')
            ->willReturn($now);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->with(
                'subscriptions',
                [
                    'group_name' => 'default',
                    'run_mode' => 'from_beginning',
                    'status' => 'new',
                    'position' => null,
                    'error_message' => null,
                    'error_previous_status' => null,
                    'error_context' => null,
                    'retry_attempt' => 0,
                    'last_saved_at' => $now,
                    'cleanup_tasks' => null,
                ],
                ['id' => 'foo'],
                ['last_saved_at' => Types::DATETIME_IMMUTABLE],
            )
            ->willReturn(1);

        $store = new DoctrineSubscriptionStore($connection, $clock);

        $store->update(new Subscription('foo'));
    }

    public function testUpdateNotFound(): void
    {
        $now = new DateTimeImmutable('2024-01-01 10:00:00');

        $clock = $this->createMock(ClockInterface::class);
        $clock
            ->expects($this->once())
            ->method('now')
            ->willReturn($now);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->willReturn(0);
        $connection
            ->method('getDatabasePlatform')
            ->willReturn(new SQLitePlatform());
        $connection
            ->expects($this->once())
            ->method('createQueryBuilder')
            ->willReturnCallback(
                static fn (): QueryBuilder => new QueryBuilder($connection),
            );
        $connection
            ->expects($this->once())
            ->method('fetchOne')
            ->with('SELECT 1 FROM subscriptions WHERE id = :id', ['id' => 'foo'])
            ->willReturn(false);

        $store = new DoctrineSubscriptionStore($connection, $clock);

        $this->expectException(SubscriptionNotFound::class);

        $store->update(new Subscription('foo'));
    }

    public function testRemove(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturnCallback(static function (string $sql, array $parameters, array $types): int {
                self::assertContains($sql, [
                    'DELETE FROM subscriptions WHERE id IN (?)',
                    'DELETE FROM subscriptions_inbox WHERE subscription_id IN (?)',
                ]);
                self::assertSame([['foo', 'bar']], $parameters);
                self::assertSame([ArrayParameterType::STRING], $types);

                return 2;
            });

        $store = new DoctrineSubscriptionStore($connection);

        $store->remove(new Subscription('foo'), new Subscription('bar'));
    }

    public function testInboxOnPostgres(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('getDatabasePlatform')
            ->with()
            ->willReturn(new PostgreSQLPlatform());
        $connection
            ->expects($this->once())
            ->method('fetchAllNumeric')
            ->with(
                'SELECT waiting.id, inbox.message_index FROM (VALUES (CAST(? AS VARCHAR), CAST(? AS BIGINT)), (CAST(? AS VARCHAR), CAST(? AS BIGINT))) AS waiting(id, after_index)
            CROSS JOIN LATERAL (
                SELECT message_index FROM subscriptions_inbox
                WHERE subscription_id = waiting.id AND message_index > waiting.after_index
                ORDER BY message_index LIMIT 10
            ) inbox',
                ['foo#a', 2147483647, 'foo#b', 1],
                [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER],
            )
            ->willReturn([
                ['foo#a', 2147483649],
                ['foo#b', 2],
                ['foo#a', 2147483648],
            ]);

        $store = new DoctrineSubscriptionStore($connection);

        self::assertSame(
            ['foo#a' => [2147483648, 2147483649], 'foo#b' => [2]],
            $store->inbox(['foo#a' => 2147483647, 'foo#b' => 1], 10),
        );
    }

    public function testInLock(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('beginTransaction');
        $connection
            ->expects($this->once())
            ->method('commit');

        $store = new DoctrineSubscriptionStore($connection);

        $value = new DateTimeImmutable();

        self::assertSame($value, $store->inLock(static fn (): DateTimeImmutable => $value));
    }

    public function testInLockRetryableException(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('beginTransaction');
        $connection
            ->expects($this->once())
            ->method('commit');

        $store = new DoctrineSubscriptionStore($connection);

        $this->expectException(TransactionCommitNotPossible::class);

        $store->inLock(static function (): void {
            throw new DeadlockException(new Exception('deadlock'), null);
        });
    }

    public function testInLockCommitNotPossible(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('beginTransaction');
        $connection
            ->expects($this->once())
            ->method('commit')
            ->willThrowException(new DriverException(new Exception('commit failed'), null));

        $store = new DoctrineSubscriptionStore($connection);

        $this->expectException(TransactionCommitNotPossible::class);

        $store->inLock(static fn (): string => 'result');
    }

    public function testConfigureSchema(): void
    {
        $connection = $this->createMock(Connection::class);

        $store = new DoctrineSubscriptionStore($connection);

        $expectedSchema = new Schema();
        $table = $expectedSchema->createTable('subscriptions');
        $table->addColumn('id', Types::STRING)
            ->setLength(255)
            ->setNotnull(true);
        $table->addColumn('group_name', Types::STRING)
            ->setLength(32)
            ->setNotnull(true);
        $table->addColumn('run_mode', Types::STRING)
            ->setLength(16)
            ->setNotnull(true);
        $table->addColumn('position', Types::BIGINT)
            ->setNotnull(false);
        $table->addColumn('status', Types::STRING)
            ->setLength(32)
            ->setNotnull(true);
        $table->addColumn('error_message', Types::TEXT)
            ->setNotnull(false);
        $table->addColumn('error_previous_status', Types::STRING)
            ->setLength(32)
            ->setNotnull(false);
        $table->addColumn('error_context', Types::JSON)
            ->setNotnull(false);
        $table->addColumn('retry_attempt', Types::INTEGER)
            ->setNotnull(true);
        $table->addColumn('last_saved_at', Types::DATETIMETZ_IMMUTABLE)
            ->setNotnull(true);
        $table->addColumn('cleanup_tasks', Types::TEXT)
            ->setNotnull(false);
        $table->addColumn('subscriber_id', Types::STRING)
            ->setLength(255)
            ->setNotnull(true);
        $table->addColumn('partition_key', Types::STRING)
            ->setLength(255)
            ->setNotnull(false);

        $table->setPrimaryKey(['id']);
        $table->addIndex(['group_name']);
        $table->addIndex(['status']);
        $table->addIndex(['partition_key', 'status']);
        $table->addIndex(['subscriber_id', 'status', 'last_saved_at']);

        $inbox = $expectedSchema->createTable('subscriptions_inbox');
        $inbox->addColumn('subscription_id', Types::STRING)
            ->setLength(255)
            ->setNotnull(true);
        $inbox->addColumn('message_index', Types::BIGINT)
            ->setNotnull(true);
        $inbox->setPrimaryKey(['subscription_id', 'message_index']);

        $schema = new Schema();
        $store->configureSchema($schema, $connection);

        self::assertEquals($expectedSchema, $schema);
    }

    public function testConfigureSchemaWithDifferentDatabase(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('getParams')
            ->willReturn(['dbname' => 'db']);

        $differentConnection = $this->createMock(Connection::class);
        $differentConnection
            ->expects($this->once())
            ->method('getParams')
            ->willReturn(['dbname' => 'db2']);

        $store = new DoctrineSubscriptionStore($connection);

        $schema = new Schema();
        $store->configureSchema($schema, $differentConnection);

        self::assertEquals(new Schema(), $schema);
    }
}
