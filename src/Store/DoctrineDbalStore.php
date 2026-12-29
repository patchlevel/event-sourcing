<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Store;

use Closure;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Patchlevel\EventSourcing\Aggregate\AggregateHeader;
use Patchlevel\EventSourcing\Message\HeaderNotFound;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;
use Patchlevel\EventSourcing\Schema\DoctrineHelper;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaConfigurator;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Store\Criteria\AggregateIdCriterion;
use Patchlevel\EventSourcing\Store\Criteria\AggregateNameCriterion;
use Patchlevel\EventSourcing\Store\Criteria\ArchivedCriterion;
use Patchlevel\EventSourcing\Store\Criteria\Criteria;
use Patchlevel\EventSourcing\Store\Criteria\EventsCriterion;
use Patchlevel\EventSourcing\Store\Criteria\FromIndexCriterion;
use Patchlevel\EventSourcing\Store\Criteria\FromPlayheadCriterion;
use Patchlevel\EventSourcing\Store\Criteria\ToIndexCriterion;
use Patchlevel\EventSourcing\Store\Header\IndexHeader;
use PDO;
use Pdo\Pgsql;

use function array_fill;
use function array_filter;
use function array_merge;
use function array_values;
use function class_exists;
use function count;
use function explode;
use function floor;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function sprintf;

use const PHP_VERSION_ID;

/** @deprecated since 3.24.0 will be removed with 4.0.0, use StreamDoctrineDbalStore instead */
final class DoctrineDbalStore implements Store, SubscriptionStore, DoctrineSchemaConfigurator
{
    /**
     * PostgreSQL has a limit of 65535 parameters in a single query.
     */
    private const MAX_UNSIGNED_SMALL_INT = 65_535;

    /**
     * Default lock id for advisory lock.
     */
    private const DEFAULT_LOCK_ID = 133742;

    /**
     * MariaDB does not support an infinite (negative) lock timeout. Very large values such as
     * PHP_INT_MAX overflow its internal timeout arithmetic and make GET_LOCK return NULL. We
     * therefore use a large but safe value (INT32_MAX minus a small buffer) as "effectively
     * infinite" wait.
     */
    private const INFINITE_MARIADB_LOCK_TIMEOUT = 2_147_482_647;

    private readonly HeadersSerializer $headersSerializer;

    /** @var array{table_name: string, aggregate_id_type: 'string'|'uuid', locking: bool, lock_id: int, lock_timeout: int} */
    private readonly array $config;

    private bool $hasLock = false;

    /** @param array{table_name?: string, aggregate_id_type?: 'string'|'uuid', locking?: bool, lock_id?: int, lock_timeout?: int} $config */
    public function __construct(
        private readonly Connection $connection,
        private readonly EventSerializer $eventSerializer,
        HeadersSerializer|null $headersSerializer = null,
        array $config = [],
    ) {
        $this->headersSerializer = $headersSerializer ?? DefaultHeadersSerializer::createDefault();

        $this->config = array_merge([
            'table_name' => 'eventstore',
            'aggregate_id_type' => 'uuid',
            'locking' => true,
            'lock_id' => self::DEFAULT_LOCK_ID,
            'lock_timeout' => -1,
        ], $config);
    }

    public function load(
        Criteria|null $criteria = null,
        int|null $limit = null,
        int|null $offset = null,
        bool $backwards = false,
    ): DoctrineDbalStoreStream {
        $builder = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->config['table_name'])
            ->orderBy('id', $backwards ? 'DESC' : 'ASC');

        $this->applyCriteria($builder, $criteria ?? new Criteria());

        $builder->setMaxResults($limit);
        $builder->setFirstResult($offset ?? 0);

        return new DoctrineDbalStoreStream(
            $this->connection->executeQuery(
                $builder->getSQL(),
                $builder->getParameters(),
                $builder->getParameterTypes(),
            ),
            $this->eventSerializer,
            $this->headersSerializer,
            $this->connection->getDatabasePlatform(),
        );
    }

    public function count(Criteria|null $criteria = null): int
    {
        $builder = $this->connection->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($this->config['table_name']);

        $this->applyCriteria($builder, $criteria ?? new Criteria());

        $result = $this->connection->fetchOne(
            $builder->getSQL(),
            $builder->getParameters(),
            $builder->getParameterTypes(),
        );

        if (!is_int($result) && !is_string($result)) {
            throw new WrongQueryResult();
        }

        return (int)$result;
    }

    private function applyCriteria(QueryBuilder $builder, Criteria $criteria): void
    {
        $criteriaList = $criteria->all();

        foreach ($criteriaList as $criterion) {
            switch ($criterion::class) {
                case AggregateNameCriterion::class:
                    $builder->andWhere('aggregate = :aggregate');
                    $builder->setParameter('aggregate', $criterion->aggregateName);
                    break;
                case AggregateIdCriterion::class:
                    $builder->andWhere('aggregate_id = :id');
                    $builder->setParameter('id', $criterion->aggregateId);
                    break;
                case FromPlayheadCriterion::class:
                    $builder->andWhere('playhead > :playhead');
                    $builder->setParameter('playhead', $criterion->fromPlayhead, Types::INTEGER);
                    break;
                case ArchivedCriterion::class:
                    $builder->andWhere('archived = :archived');
                    $builder->setParameter('archived', $criterion->archived, Types::BOOLEAN);
                    break;
                case FromIndexCriterion::class:
                    $builder->andWhere('id > :fromIndex');
                    $builder->setParameter('fromIndex', $criterion->fromIndex, Types::INTEGER);
                    break;
                case ToIndexCriterion::class:
                    $builder->andWhere('id < :toIndex');
                    $builder->setParameter('toIndex', $criterion->toIndex, Types::INTEGER);
                    break;
                case EventsCriterion::class:
                    $builder->andWhere('event IN (:events)');
                    $builder->setParameter('events', $criterion->events, ArrayParameterType::STRING);
                    break;
                default:
                    throw new UnsupportedCriterion($criterion::class);
            }
        }
    }

    public function save(Message ...$messages): void
    {
        if ($messages === []) {
            return;
        }

        $this->transactional(
            function () use ($messages): void {
                /** @var array<string, int> $achievedUntilPlayhead */
                $achievedUntilPlayhead = [];

                $booleanType = Type::getType(Types::BOOLEAN);
                $dateTimeType = Type::getType(Types::DATETIMETZ_IMMUTABLE);

                $columns = [
                    'aggregate',
                    'aggregate_id',
                    'playhead',
                    'event',
                    'payload',
                    'recorded_on',
                    'new_stream_start',
                    'archived',
                    'custom_headers',
                ];

                $columnsLength = count($columns);
                $batchSize = (int)floor(self::MAX_UNSIGNED_SMALL_INT / $columnsLength);
                $placeholder = implode(', ', array_fill(0, $columnsLength, '?'));

                $parameters = [];
                $placeholders = [];
                /** @var array<int<0, max>, Type> $types */
                $types = [];
                $position = 0;
                foreach ($messages as $message) {
                    /** @var int<0, max> $offset */
                    $offset = $position * $columnsLength;
                    $placeholders[] = $placeholder;

                    $data = $this->eventSerializer->serialize($message->event());

                    try {
                        $aggregateHeader = $message->header(AggregateHeader::class);
                    } catch (HeaderNotFound $e) {
                        throw new MissingDataForStorage($e->name, $e);
                    }

                    $parameters[] = $aggregateHeader->aggregateName;
                    $parameters[] = $aggregateHeader->aggregateId;
                    $parameters[] = $aggregateHeader->playhead;
                    $parameters[] = $data->name;
                    $parameters[] = $data->payload;

                    $parameters[] = $aggregateHeader->recordedOn;
                    $types[$offset + 5] = $dateTimeType;

                    $streamStart = $message->hasHeader(StreamStartHeader::class);

                    if ($streamStart) {
                        $key = $aggregateHeader->aggregateName . '/' . $aggregateHeader->aggregateId;
                        $achievedUntilPlayhead[$key] = $aggregateHeader->playhead;
                    }

                    $parameters[] = $streamStart;
                    $types[$offset + 6] = $booleanType;

                    $parameters[] = $message->hasHeader(ArchivedHeader::class);
                    $types[$offset + 7] = $booleanType;

                    $parameters[] = $this->headersSerializer->serialize($this->getCustomHeaders($message));

                    $position++;

                    if ($position !== $batchSize) {
                        continue;
                    }

                    $this->executeSave($columns, $placeholders, $parameters, $types, $this->connection);

                    $parameters = [];
                    $placeholders = [];
                    $types = [];

                    $position = 0;
                }

                if ($position !== 0) {
                    $this->executeSave($columns, $placeholders, $parameters, $types, $this->connection);
                }

                foreach ($achievedUntilPlayhead as $key => $playhead) {
                    [$aggregateName, $aggregateId] = explode('/', $key);

                    $this->connection->executeStatement(
                        sprintf(
                            <<<'SQL'
                            UPDATE %s
                            SET archived = true
                            WHERE aggregate = :aggregate
                            AND aggregate_id = :aggregate_id
                            AND playhead < :playhead
                            AND archived = false
                            SQL,
                            $this->config['table_name'],
                        ),
                        [
                            'aggregate' => $aggregateName,
                            'aggregate_id' => $aggregateId,
                            'playhead' => $playhead,
                        ],
                    );
                }
            },
        );
    }

    /**
     * @param Closure():ClosureReturn $function
     *
     * @template ClosureReturn
     */
    public function transactional(Closure $function): void
    {
        if ($this->hasLock || !$this->config['locking']) {
            $this->connection->transactional($function);

            return;
        }

        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof MariaDBPlatform || $platform instanceof MySQLPlatform) {
            // GET_LOCK is bound to the session, not the transaction. It must be released after the commit,
            // otherwise other writers can commit before this transaction is visible.
            $this->lock();

            try {
                $this->connection->transactional($function);
            } finally {
                $this->unlock();
            }

            return;
        }

        $this->connection->transactional(function () use ($function): void {
            $this->lock();
            try {
                $function();
            } finally {
                $this->unlock();
            }
        });
    }

    public function configureSchema(Schema $schema, Connection $connection): void
    {
        if (!DoctrineHelper::sameDatabase($this->connection, $connection)) {
            return;
        }

        $table = $schema->createTable($this->config['table_name']);

        $table->addColumn('id', Types::BIGINT)
            ->setAutoincrement(true);
        $table->addColumn('aggregate', Types::STRING)
            ->setLength(255)
            ->setNotnull(true);
        $table->addColumn(
            'aggregate_id',
            $this->config['aggregate_id_type'] === 'uuid' ? Types::GUID : Types::STRING,
        )
            ->setLength(36)
            ->setNotnull(true);
        $table->addColumn('playhead', Types::INTEGER)
            ->setNotnull(true);
        $table->addColumn('event', Types::STRING)
            ->setLength(255)
            ->setNotnull(true);
        $table->addColumn('payload', Types::JSON)
            ->setNotnull(true);
        $table->addColumn('recorded_on', Types::DATETIMETZ_IMMUTABLE)
            ->setNotnull(true);
        $table->addColumn('new_stream_start', Types::BOOLEAN)
            ->setNotnull(true)
            ->setDefault(false);
        $table->addColumn('archived', Types::BOOLEAN)
            ->setNotnull(true)
            ->setDefault(false);
        $table->addColumn('custom_headers', Types::JSON)
            ->setNotnull(true);

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['aggregate', 'aggregate_id', 'playhead']);
        $table->addIndex(['aggregate', 'aggregate_id', 'playhead', 'archived']);
    }

    /** @return list<object> */
    private function getCustomHeaders(Message $message): array
    {
        $filteredHeaders = [
            IndexHeader::class,
            AggregateHeader::class,
            StreamStartHeader::class,
            ArchivedHeader::class,
        ];

        return array_values(
            array_filter(
                $message->headers(),
                static fn (object $header) => !in_array($header::class, $filteredHeaders, true),
            ),
        );
    }

    public function supportSubscription(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform && class_exists(PDO::class);
    }

    public function wait(int $timeoutMilliseconds): void
    {
        if (!$this->supportSubscription()) {
            return;
        }

        $this->connection->executeStatement(sprintf('LISTEN "%s"', $this->config['table_name']));

        if (PHP_VERSION_ID >= 80400) {
            /** @var Pgsql $nativeConnection */
            $nativeConnection = $this->connection->getNativeConnection();
            $nativeConnection->getNotify(PDO::FETCH_ASSOC, $timeoutMilliseconds);
        } else {
            /** @var PDO $nativeConnection */
            $nativeConnection = $this->connection->getNativeConnection();
            $nativeConnection->pgsqlGetNotify(PDO::FETCH_ASSOC, $timeoutMilliseconds);
        }
    }

    public function setupSubscription(): void
    {
        if (!$this->supportSubscription()) {
            return;
        }

        $functionName = $this->createTriggerFunctionName();

        $this->connection->executeStatement(sprintf(
            <<<'SQL'
                CREATE OR REPLACE FUNCTION %1$s() RETURNS TRIGGER AS $$
                    BEGIN
                        PERFORM pg_notify('%2$s', 'update');
                        RETURN NEW;
                    END;
                $$ LANGUAGE plpgsql;
                SQL,
            $functionName,
            $this->config['table_name'],
        ));

        $this->connection->executeStatement(sprintf(
            'DROP TRIGGER IF EXISTS notify_trigger ON %s;',
            $this->config['table_name'],
        ));
        $this->connection->executeStatement(sprintf(
            'CREATE TRIGGER notify_trigger AFTER INSERT OR UPDATE ON %1$s FOR EACH ROW EXECUTE PROCEDURE %2$s();',
            $this->config['table_name'],
            $functionName,
        ));
    }

    public function connection(): Connection
    {
        return $this->connection;
    }

    private function createTriggerFunctionName(): string
    {
        $tableConfig = explode('.', $this->config['table_name']);

        if (count($tableConfig) === 1) {
            return sprintf('notify_%1$s', $tableConfig[0]);
        }

        return sprintf('%1$s.notify_%2$s', $tableConfig[0], $tableConfig[1]);
    }

    /**
     * @param array<string>               $columns
     * @param array<string>               $placeholders
     * @param list<mixed>                 $parameters
     * @param array<0|positive-int, Type> $types
     */
    private function executeSave(
        array $columns,
        array $placeholders,
        array $parameters,
        array $types,
        Connection $connection,
    ): void {
        $query = sprintf(
            "INSERT INTO %s (%s) VALUES\n(%s)",
            $this->config['table_name'],
            implode(', ', $columns),
            implode("),\n(", $placeholders),
        );

        try {
            $connection->executeStatement($query, $parameters, $types);
        } catch (UniqueConstraintViolationException $e) {
            throw new UniqueConstraintViolation($e);
        }
    }

    private function lock(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(
                sprintf(
                    'SELECT pg_advisory_xact_lock(%s)',
                    $this->config['lock_id'],
                ),
            );

            $this->hasLock = true;

            return;
        }

        if ($platform instanceof MariaDBPlatform || $platform instanceof MySQLPlatform) {
            $lockTimeout = $this->config['lock_timeout'];

            if ($platform instanceof MariaDBPlatform && $lockTimeout < 0) {
                $lockTimeout = self::INFINITE_MARIADB_LOCK_TIMEOUT;
            }

            $result = $this->connection->fetchOne(
                sprintf(
                    'SELECT GET_LOCK("%s", %d)',
                    $this->config['lock_id'],
                    $lockTimeout,
                ),
            );

            if ($result === 0) {
                throw LockCouldNotBeAcquired::byTimeout($this->config['lock_id'], $this->config['lock_timeout']);
            }

            if ($result !== 1) {
                throw LockCouldNotBeAcquired::byError($this->config['lock_id']);
            }

            $this->hasLock = true;

            return;
        }

        if ($platform instanceof SQLitePlatform) {
            $this->hasLock = true;

            return; // sql locking is not needed because of file locking
        }

        throw new LockingNotImplemented($platform::class);
    }

    private function unlock(): void
    {
        $this->hasLock = false;

        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            return; // lock is released automatically after transaction
        }

        if ($platform instanceof MariaDBPlatform || $platform instanceof MySQLPlatform) {
            $result = $this->connection->fetchOne(
                sprintf(
                    'SELECT RELEASE_LOCK("%s")',
                    $this->config['lock_id'],
                ),
            );

            if ($result === 0) {
                throw LockCouldNotBeFreed::notOurs($this->config['lock_id']);
            }

            if ($result !== 1) {
                throw LockCouldNotBeFreed::notExist($this->config['lock_id']);
            }

            return;
        }

        if ($platform instanceof SQLitePlatform) {
            return; // sql locking is not needed because of file locking
        }

        throw new LockingNotImplemented($platform::class);
    }
}
