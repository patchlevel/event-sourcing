<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Container;

use ArrayObject;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Patchlevel\EventSourcing\Attribute\Answer;
use Patchlevel\EventSourcing\Attribute\Event;
use Patchlevel\EventSourcing\Attribute\EventTag;
use Patchlevel\EventSourcing\Attribute\Handle;
use Patchlevel\EventSourcing\Attribute\OnFailed;
use Patchlevel\EventSourcing\Attribute\Processor;
use Patchlevel\EventSourcing\Attribute\Projector;
use Patchlevel\EventSourcing\Attribute\RetryStrategy as RetryStrategyName;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\Attribute\Subscriber;
use Patchlevel\EventSourcing\Causation\CausationCommandBus;
use Patchlevel\EventSourcing\Causation\CausationConsumer;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Clock\FrozenClock;
use Patchlevel\EventSourcing\Clock\SystemClock;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\CommandBus\InstantRetryCommandBus;
use Patchlevel\EventSourcing\Console\Command\DebugCommand;
use Patchlevel\EventSourcing\Console\Command\ShowAggregateCommand;
use Patchlevel\EventSourcing\Console\Command\ShowCommand;
use Patchlevel\EventSourcing\Console\Command\StoreMigrateCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionBootCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionPauseCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionReactivateCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionRemoveCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionRunCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionSetupCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionStatusCommand;
use Patchlevel\EventSourcing\Console\Command\SubscriptionTeardownCommand;
use Patchlevel\EventSourcing\Console\Command\WatchCommand;
use Patchlevel\EventSourcing\Container\Configuration;
use Patchlevel\EventSourcing\Container\Container;
use Patchlevel\EventSourcing\Container\Factory;
use Patchlevel\EventSourcing\Container\InvalidConfiguration;
use Patchlevel\EventSourcing\Cryptography\DoctrineCipherKeyStore;
use Patchlevel\EventSourcing\DecisionModel\DecisionFactory;
use Patchlevel\EventSourcing\DecisionModel\EventAppender;
use Patchlevel\EventSourcing\EventBus\AttributeListenerProvider;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\EventBus\DefaultConsumer;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;
use Patchlevel\EventSourcing\EventBus\EventBus;
use Patchlevel\EventSourcing\EventBus\ListenerProvider;
use Patchlevel\EventSourcing\Message\Context\ChainContextPropagator;
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Decorator\ChainMessageDecorator;
use Patchlevel\EventSourcing\Message\Decorator\ContextDecorator;
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Message\Serializer\DefaultHeadersSerializer;
use Patchlevel\EventSourcing\Message\Serializer\HeadersSerializer;
use Patchlevel\EventSourcing\Message\Translator\ExcludeEventTranslator;
use Patchlevel\EventSourcing\Message\Translator\ExtractEventTagTranslator;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataAwareMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootMetadataFactory;
use Patchlevel\EventSourcing\Metadata\AggregateRoot\AggregateRootRegistry;
use Patchlevel\EventSourcing\Metadata\Event\AttributeEventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\EventMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Event\EventRegistry;
use Patchlevel\EventSourcing\Metadata\Message\AttributeMessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistry;
use Patchlevel\EventSourcing\Metadata\Message\MessageHeaderRegistryFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\AttributeSubscriberMetadataFactory;
use Patchlevel\EventSourcing\Metadata\Subscriber\SubscriberMetadataFactory;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;
use Patchlevel\EventSourcing\OpenTelemetry\TracingCommandBus;
use Patchlevel\EventSourcing\OpenTelemetry\TracingConsumer;
use Patchlevel\EventSourcing\OpenTelemetry\TracingEventAppender;
use Patchlevel\EventSourcing\OpenTelemetry\TracingQueryBus;
use Patchlevel\EventSourcing\OpenTelemetry\TracingRepositoryManager;
use Patchlevel\EventSourcing\Projection\ProjectionBuilder;
use Patchlevel\EventSourcing\Projection\StoreProjectionBuilder;
use Patchlevel\EventSourcing\QueryBus\QueryBus;
use Patchlevel\EventSourcing\QueryBus\SyncQueryBus;
use Patchlevel\EventSourcing\Repository\AggregateOutdated;
use Patchlevel\EventSourcing\Repository\DefaultRepositoryManager;
use Patchlevel\EventSourcing\Repository\MessageDecorator\SplitStreamDecorator;
use Patchlevel\EventSourcing\Repository\RepositoryManager;
use Patchlevel\EventSourcing\Schema\DoctrineSchemaListener;
use Patchlevel\EventSourcing\Schema\SchemaDirector;
use Patchlevel\EventSourcing\Serializer\AttributeEventTagExtractor;
use Patchlevel\EventSourcing\Serializer\DefaultEventSerializer;
use Patchlevel\EventSourcing\Serializer\Encoder\Encoder;
use Patchlevel\EventSourcing\Serializer\Encoder\JsonEncoder;
use Patchlevel\EventSourcing\Serializer\EventSerializer;
use Patchlevel\EventSourcing\Serializer\EventTagExtractor;
use Patchlevel\EventSourcing\Snapshot\Adapter\InMemorySnapshotAdapter;
use Patchlevel\EventSourcing\Snapshot\Adapter\Psr16SnapshotAdapter;
use Patchlevel\EventSourcing\Snapshot\Adapter\Psr6SnapshotAdapter;
use Patchlevel\EventSourcing\Snapshot\AdapterRepository;
use Patchlevel\EventSourcing\Snapshot\DefaultSnapshotStore;
use Patchlevel\EventSourcing\Snapshot\SnapshotStore;
use Patchlevel\EventSourcing\Store\Dbal\PostgreSQLPlatform;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Header\TagsHeader;
use Patchlevel\EventSourcing\Store\ReadOnlyStore;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Store\StreamDoctrineDbalStore;
use Patchlevel\EventSourcing\Store\StreamStartHeader;
use Patchlevel\EventSourcing\Store\TaggableDoctrineDbalStore;
use Patchlevel\EventSourcing\Subscription\Cleanup\Cleaner;
use Patchlevel\EventSourcing\Subscription\Cleanup\Dbal\DropTableTask;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Boot;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\Event\OnSubscriptionRemoved;
use Patchlevel\EventSourcing\Subscription\Engine\EventFilteredStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\GapResolverStoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\MessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\StoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCall;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberCallType;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriberMiddleware;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\ThrowOnErrorSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Lookup\Lookup;
use Patchlevel\EventSourcing\Subscription\Repository\RunSubscriptionEngineRepositoryManager;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\ClockBasedRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\NoRetryStrategy;
use Patchlevel\EventSourcing\Subscription\RetryStrategy\RetryStrategyRepository;
use Patchlevel\EventSourcing\Subscription\RunMode;
use Patchlevel\EventSourcing\Subscription\Store\DoctrineSubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Store\SubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\EventEmitter\EventEmitter;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscriber\SubscriberAccessorRepository;
use Patchlevel\EventSourcing\Subscription\Subscription;
use Patchlevel\EventSourcing\Tests\Unit\Container\Fixture\ArrayContainer;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\CreateProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Email;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\OtherQueryProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Profile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\QueryAnsweringProjection;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\QueryProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\SplittingEvent;
use Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry\RecordingTracerProvider;
use Patchlevel\Hydrator\Extension\Cryptography\BaseCryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\Cipher\CipherKeyFactory;
use Patchlevel\Hydrator\Extension\Cryptography\Cryptographer;
use Patchlevel\Hydrator\Extension\Cryptography\Store\CipherKeyStore;
use Patchlevel\Hydrator\Extension\Upcast\CallbackUpcaster;
use Patchlevel\Hydrator\Hydrator;
use Patchlevel\Hydrator\StackHydrator;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_keys;
use function array_map;
use function count;
use function is_string;
use function strtolower;

final class FactoryTest extends TestCase
{
    public function testCreateConnectionUrlContainer(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(TracingRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(StoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertFalse($container->has(CipherKeyFactory::class));
        self::assertFalse($container->has(CipherKeyStore::class));
        self::assertFalse($container->has(Cryptographer::class));
    }

    public function testCreateConnectionServiceContainer(): void
    {
        $connection = DriverManager::getConnection((new DsnParser())->parse('sqlite3:///:memory:'));
        $configuration = [
            'connection' => ['service' => 'app.connection'],
            'services' => ['app.connection' => $connection],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(TracingRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertSame($connection, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(StoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertFalse($container->has(CipherKeyFactory::class));
        self::assertFalse($container->has(CipherKeyStore::class));
        self::assertFalse($container->has(Cryptographer::class));
    }

    public function testCreateWithFeatures(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(TracingRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(GapResolverStoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertInstanceOf(DoctrineCipherKeyStore::class, $container->get(CipherKeyStore::class));
        self::assertInstanceOf(BaseCryptographer::class, $container->get(Cryptographer::class));
    }

    public function testCreateWithSyncSubscriptionsAndThrowOnError(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true, 'sync' => ['throw_on_error' => true]],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(GapResolverStoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(ThrowOnErrorSubscriptionEngine::class, $container->get(Factory::SUBSCRIPTION_SYNC_ENGINE_ID));
        self::assertInstanceOf(RunSubscriptionEngineRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertInstanceOf(DoctrineCipherKeyStore::class, $container->get(CipherKeyStore::class));
        self::assertInstanceOf(BaseCryptographer::class, $container->get(Cryptographer::class));
    }

    public function testCreateWithSyncSubscriptionsAndCatchUpLimit(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true, 'sync' => ['throw_on_error' => true, 'catch_up_limit' => 10]],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(GapResolverStoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(ThrowOnErrorSubscriptionEngine::class, $container->get(Factory::SUBSCRIPTION_SYNC_ENGINE_ID));
        self::assertInstanceOf(RunSubscriptionEngineRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertInstanceOf(DoctrineCipherKeyStore::class, $container->get(CipherKeyStore::class));
        self::assertInstanceOf(BaseCryptographer::class, $container->get(Cryptographer::class));
    }

    public function testCreateWithEventBus(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true],
            'event_bus' => true,
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(TracingRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(GapResolverStoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertInstanceOf(AttributeListenerProvider::class, $container->get(ListenerProvider::class));
        self::assertInstanceOf(CausationConsumer::class, $container->get(Consumer::class));
        self::assertInstanceOf(DefaultEventBus::class, $container->get(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertInstanceOf(DoctrineCipherKeyStore::class, $container->get(CipherKeyStore::class));
        self::assertInstanceOf(BaseCryptographer::class, $container->get(Cryptographer::class));
    }

    public function testCreateWithSnapshots(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true],
            'snapshot_stores' => ['default' => new InMemorySnapshotAdapter()],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(TracingRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(GapResolverStoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertInstanceOf(DefaultSnapshotStore::class, $container->get(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertInstanceOf(DoctrineCipherKeyStore::class, $container->get(CipherKeyStore::class));
        self::assertInstanceOf(BaseCryptographer::class, $container->get(Cryptographer::class));
    }

    public function testCreateWithRetryStrategy(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true, 'retry_strategies' => ['default' => ['type' => 'clock_based', 'options' => ['base_delay' => 10]]]],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(TracingRepositoryManager::class, $container->get(RepositoryManager::class));
        self::assertInstanceOf(AttributeEventMetadataFactory::class, $container->get(EventMetadataFactory::class));
        self::assertInstanceOf(JsonEncoder::class, $container->get(Encoder::class));
        self::assertInstanceOf(AttributeMessageHeaderRegistryFactory::class, $container->get(MessageHeaderRegistryFactory::class));
        self::assertInstanceOf(AggregateRootMetadataAwareMetadataFactory::class, $container->get(AggregateRootMetadataFactory::class));
        self::assertInstanceOf(AttributeSubscriberMetadataFactory::class, $container->get(SubscriberMetadataFactory::class));
        self::assertInstanceOf(Connection::class, $container->get(Factory::CONNECTION_ID));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
        self::assertInstanceOf(EventRegistry::class, $container->get(EventRegistry::class));
        self::assertInstanceOf(DefaultEventSerializer::class, $container->get(EventSerializer::class));
        self::assertInstanceOf(MessageHeaderRegistry::class, $container->get(MessageHeaderRegistry::class));
        self::assertInstanceOf(DefaultHeadersSerializer::class, $container->get(HeadersSerializer::class));
        self::assertInstanceOf(StackHydrator::class, $container->get(Hydrator::class));
        self::assertInstanceOf(SystemClock::class, $container->get(ClockInterface::class));
        self::assertInstanceOf(AggregateRootRegistry::class, $container->get(AggregateRootRegistry::class));
        self::assertInstanceOf(ShowCommand::class, $container->get(ShowCommand::class));
        self::assertInstanceOf(ShowAggregateCommand::class, $container->get(ShowAggregateCommand::class));
        self::assertInstanceOf(WatchCommand::class, $container->get(WatchCommand::class));
        self::assertInstanceOf(DebugCommand::class, $container->get(DebugCommand::class));
        self::assertInstanceOf(ChainMessageDecorator::class, $container->get(MessageDecorator::class));
        self::assertInstanceOf(SplitStreamDecorator::class, $container->get(SplitStreamDecorator::class));
        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(TracingQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(GapResolverStoreMessageLoader::class, $container->get(MessageLoader::class));
        self::assertFalse($container->has(ListenerProvider::class));
        self::assertFalse($container->has(Consumer::class));
        self::assertFalse($container->has(EventBus::class));
        self::assertFalse($container->has(SnapshotStore::class));
        self::assertInstanceOf(RetryStrategyRepository::class, $container->get(RetryStrategyRepository::class));
        self::assertInstanceOf(DoctrineSubscriptionStore::class, $container->get(SubscriptionStore::class));
        self::assertInstanceOf(MetadataSubscriberAccessorRepository::class, $container->get(SubscriberAccessorRepository::class));
        self::assertInstanceOf(DefaultSubscriptionEngine::class, $container->get(SubscriptionEngine::class));
        self::assertInstanceOf(SubscriptionSetupCommand::class, $container->get(SubscriptionSetupCommand::class));
        self::assertInstanceOf(SubscriptionBootCommand::class, $container->get(SubscriptionBootCommand::class));
        self::assertInstanceOf(SubscriptionRunCommand::class, $container->get(SubscriptionRunCommand::class));
        self::assertInstanceOf(SubscriptionTeardownCommand::class, $container->get(SubscriptionTeardownCommand::class));
        self::assertInstanceOf(SubscriptionRemoveCommand::class, $container->get(SubscriptionRemoveCommand::class));
        self::assertInstanceOf(SubscriptionStatusCommand::class, $container->get(SubscriptionStatusCommand::class));
        self::assertInstanceOf(SubscriptionPauseCommand::class, $container->get(SubscriptionPauseCommand::class));
        self::assertInstanceOf(SubscriptionReactivateCommand::class, $container->get(SubscriptionReactivateCommand::class));
        self::assertInstanceOf(DoctrineCipherKeyStore::class, $container->get(CipherKeyStore::class));
        self::assertInstanceOf(BaseCryptographer::class, $container->get(Cryptographer::class));
    }

    public function testCreateWithReadOnlyStore(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['read_only' => true],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(ReadOnlyStore::class, $container->get(Store::class));
    }

    public function testCreateWithUpcasters(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => [
                'upcasters' => [
                    'before_encoding' => [
                        CallbackUpcaster::forClass(
                            ProfileCreated::class,
                            static function (array $data): array {
                                $data['email'] = $data['mail'];
                                unset($data['mail']);

                                return $data;
                            },
                        ),
                    ],
                    'before_transform' => ['upcaster.lower_email'],
                ],
            ],
            'services' => [
                'upcaster.lower_email' => CallbackUpcaster::forClass(
                    ProfileCreated::class,
                    static function (array $data): array {
                        if (!is_string($data['email'])) {
                            return $data;
                        }

                        $data['email'] = strtolower($data['email']);

                        return $data;
                    },
                ),
            ],
        ];
        $container = Factory::create($configuration);

        $event = $container->get(Hydrator::class)->hydrate(
            ProfileCreated::class,
            ['profileId' => '1', 'mail' => 'Info@Patchlevel.de'],
        );

        self::assertSame('info@patchlevel.de', $event->email->toString());
    }

    public function testUserServiceReplacesDefaultService(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2020-01-01 00:00:00'));
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'services' => [ClockInterface::class => $clock],
        ];
        $container = Factory::create($configuration);

        self::assertSame($clock, $container->get(ClockInterface::class));
    }

    public function testUserServiceReplacesAliasedDefaultService(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2020-01-01 00:00:00'));
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'services' => [SystemClock::class => $clock],
        ];
        $container = Factory::create($configuration);

        self::assertSame($clock, $container->get(ClockInterface::class));
    }

    public function testCustomEventBusService(): void
    {
        $eventBus = new DefaultEventBus(new DefaultConsumer(new AttributeListenerProvider([])));
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'event_bus' => ['type' => 'custom', 'service' => 'app.event_bus'],
            'services' => ['app.event_bus' => $eventBus],
        ];
        $container = Factory::create($configuration);

        self::assertSame($eventBus, $container->get(EventBus::class));
    }

    public function testConnectionIsAliasedForConnectionUrl(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
        ];
        $container = Factory::create($configuration);

        self::assertSame($container->get(Factory::CONNECTION_ID), $container->get(Connection::class));
    }

    public function testRegisterBridges(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'hydrator' => ['default_lazy' => true, 'cryptography' => true, 'lifecycle' => true],
            'subscription' => ['gap_detection' => true],
        ];
        $container = Factory::create($configuration);

        $services = [];
        Factory::registerBridges(
            $container,
            static function (string $id, callable $factory) use (&$services): void {
                $services[$id] = $factory();
            },
        );

        self::assertSame(
            [
                RepositoryManager::class,
                CommandBus::class,
                QueryBus::class,
                Store::class,
                SubscriptionEngine::class,
                SubscriptionStore::class,
                SchemaDirector::class,
                DoctrineSchemaListener::class,
                Connection::class,
                ClockInterface::class,
                EventSerializer::class,
                HeadersSerializer::class,
                EventTagExtractor::class,
                Hydrator::class,
                AggregateRootRegistry::class,
                EventRegistry::class,
                CipherKeyStore::class,
                Cryptographer::class,
                CausationContext::class,
                ContextPropagator::class,
            ],
            array_keys($services),
        );
        self::assertSame($container->get(CipherKeyStore::class), $services[CipherKeyStore::class]);
    }

    public function testSnapshotAdapterDefinitions(): void
    {
        $customAdapter = new InMemorySnapshotAdapter();
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'snapshot_stores' => [
                'memory' => new InMemorySnapshotAdapter(),
                'psr6' => ['type' => 'psr6', 'service' => 'app.cache_pool'],
                'psr16' => ['type' => 'psr16', 'service' => 'app.simple_cache'],
                'custom' => ['type' => 'custom', 'service' => 'app.snapshot_adapter'],
            ],
            'services' => [
                'app.cache_pool' => new ArrayAdapter(),
                'app.simple_cache' => new Psr16Cache(new ArrayAdapter()),
                'app.snapshot_adapter' => $customAdapter,
            ],
        ];
        $container = Factory::create($configuration);

        $adapterRepository = $container->get(AdapterRepository::class);

        self::assertInstanceOf(DefaultSnapshotStore::class, $container->get(SnapshotStore::class));
        self::assertInstanceOf(InMemorySnapshotAdapter::class, $adapterRepository->get('memory'));
        self::assertInstanceOf(Psr6SnapshotAdapter::class, $adapterRepository->get('psr6'));
        self::assertInstanceOf(Psr16SnapshotAdapter::class, $adapterRepository->get('psr16'));
        self::assertSame($customAdapter, $adapterRepository->get('custom'));
    }

    public function testCommandHandlers(): void
    {
        $handler = new class () {
            public CreateProfile|null $command = null;

            #[Handle]
            public function handle(CreateProfile $command): void
            {
                $this->command = $command;
            }
        };

        $serviceHandler = new class () {
            public QueryProfile|null $command = null;

            #[Handle]
            public function handle(QueryProfile $command): void
            {
                $this->command = $command;
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'command_bus' => ['handlers' => [$handler, 'app.command_handler']],
            'services' => ['app.command_handler' => $serviceHandler],
        ];
        $container = Factory::create($configuration);

        $createProfile = new CreateProfile(ProfileId::fromString('1'), 'John');
        $queryProfile = new QueryProfile(ProfileId::fromString('1'));

        $container->get(CommandBus::class)->dispatch($createProfile);
        $container->get(CommandBus::class)->dispatch($queryProfile);

        self::assertSame($createProfile, $handler->command);
        self::assertSame($queryProfile, $serviceHandler->command);
    }

    public function testQueryHandlers(): void
    {
        $handler = new class () {
            #[Answer]
            public function answer(OtherQueryProfile $query): string
            {
                return 'other';
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'query_bus' => ['handlers' => [$handler, 'app.query_handler']],
            'services' => ['app.query_handler' => new QueryAnsweringProjection()],
        ];
        $container = Factory::create($configuration);

        $queryBus = $container->get(QueryBus::class);

        self::assertSame('found', $queryBus->dispatch(new QueryProfile(ProfileId::fromString('1'))));
        self::assertSame('other', $queryBus->dispatch(new OtherQueryProfile(ProfileId::fromString('1'))));
    }

    public function testCommands(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['migrate_to_new_store' => true],
        ];
        $container = Factory::create($configuration);

        self::assertSame(
            [
                'event-sourcing:show',
                'event-sourcing:show-aggregate',
                'event-sourcing:watch',
                'event-sourcing:debug',
                'event-sourcing:database:create',
                'event-sourcing:database:drop',
                'event-sourcing:schema:create',
                'event-sourcing:schema:update',
                'event-sourcing:schema:drop',
                'event-sourcing:subscription:setup',
                'event-sourcing:subscription:boot',
                'event-sourcing:subscription:run',
                'event-sourcing:subscription:teardown',
                'event-sourcing:subscription:remove',
                'event-sourcing:subscription:status',
                'event-sourcing:subscription:pause',
                'event-sourcing:subscription:reactivate',
                'event-sourcing:subscription:refresh',
                'event-sourcing:store:migrate',
                'event-sourcing:migration:diff',
                'event-sourcing:migration:migrate',
                'event-sourcing:migration:current',
                'event-sourcing:migration:execute',
                'event-sourcing:migration:status',
            ],
            array_map(static fn (Command $command): string|null => $command->getName(), Factory::commands($container)),
        );
    }

    public function testRetryStrategyDefinitionWithoutOptions(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'subscription' => [
                'retry_strategies' => [
                    'default' => ['type' => 'clock_based'],
                    'no_retry' => ['type' => 'no_retry'],
                ],
            ],
        ];
        $container = Factory::create($configuration);

        $repository = $container->get(RetryStrategyRepository::class);

        self::assertEquals(
            new ClockBasedRetryStrategy($container->get(ClockInterface::class)),
            $repository->get('default'),
        );
        self::assertInstanceOf(NoRetryStrategy::class, $repository->get('no_retry'));
    }

    public function testCleanerDropsDbalTables(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
        ];
        $container = Factory::create($configuration);

        $connection = $container->get(Connection::class);
        $connection->executeStatement('CREATE TABLE projection_profile (id VARCHAR(36) NOT NULL)');

        $container->get(Cleaner::class)->cleanup(
            new Subscription('profile', cleanupTasks: [new DropTableTask('projection_profile')]),
        );

        self::assertFalse($connection->createSchemaManager()->tablesExist(['projection_profile']));
    }

    public function testStoreMigrationIntoAnotherStreamStore(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => [
                'migrate_to_new_store' => [
                    'type' => Configuration::STORE_DBAL_STREAM,
                    'options' => ['table_name' => 'new_event_store'],
                    'translators' => [new ExcludeEventTranslator([ProfileCreated::class])],
                ],
            ],
        ];
        $container = Factory::create($configuration);

        $newStore = $container->get(Factory::NEW_STORE_ID);

        self::assertInstanceOf(StreamDoctrineDbalStore::class, $newStore);
        self::assertNotSame($container->get(Store::class), $newStore);
        self::assertTrue($container->has(StoreMigrateCommand::class));
    }

    public function testCreateWithTaggableStore(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'dbal_taggable', 'options' => ['default_stream_name' => 'course']],
            'dcb' => true,
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(TaggableDoctrineDbalStore::class, $container->get(Store::class));
        self::assertTrue($container->has(DecisionFactory::class));
        $container->get(DecisionFactory::class);
        self::assertInstanceOf(TracingEventAppender::class, $container->get(EventAppender::class));
        self::assertInstanceOf(AttributeEventTagExtractor::class, $container->get(EventTagExtractor::class));
    }

    public function testTaggableStoreTagsAggregateEvents(): void
    {
        $event = new #[Event('tagged')]
        class ('1') {
            public function __construct(
                #[EventTag(prefix: 'profile')]
                public string $id,
            ) {
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'dbal_taggable'],
            'dcb' => true,
        ];
        $container = Factory::create($configuration);

        $message = $container->get(MessageDecorator::class)(Message::create($event));

        self::assertEquals(new TagsHeader(['profile:1']), $message->header(TagsHeader::class));
    }

    public function testStreamStoreDoesNotTagAggregateEvents(): void
    {
        $event = new #[Event('tagged')]
        class ('1') {
            public function __construct(
                #[EventTag(prefix: 'profile')]
                public string $id,
            ) {
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
        ];
        $container = Factory::create($configuration);

        $message = $container->get(MessageDecorator::class)(Message::create($event));

        self::assertFalse($message->hasHeader(TagsHeader::class));
        self::assertFalse($container->has(DecisionFactory::class));
        self::assertFalse($container->has(EventAppender::class));
    }

    public function testAggregateEventsCanSplitTheStream(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
        ];
        $container = Factory::create($configuration);

        $message = $container->get(MessageDecorator::class)(
            Message::create(new SplittingEvent(Email::fromString('info@patchlevel.de'), 1)),
        );

        self::assertTrue($message->hasHeader(StreamStartHeader::class));
    }

    public function testInMemoryStoreProvidesDecisionModel(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'dcb' => true,
        ];
        $container = Factory::create($configuration);

        self::assertTrue($container->has(DecisionFactory::class));
        $container->get(DecisionFactory::class);
        self::assertInstanceOf(TracingEventAppender::class, $container->get(EventAppender::class));
    }

    public function testStoreMigrationIntoTaggableStoreIsPartOfSchema(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => [
                'migrate_to_new_store' => [
                    'type' => Configuration::STORE_DBAL_TAGGABLE,
                    'options' => ['table_name' => 'new_event_store'],
                    'translators' => [new ExtractEventTagTranslator()],
                ],
            ],
        ];
        $container = Factory::create($configuration);

        $container->get(SchemaDirector::class)->create();

        self::assertInstanceOf(TaggableDoctrineDbalStore::class, $container->get(Factory::NEW_STORE_ID));
        self::assertTrue(
            $container->get(Connection::class)->createSchemaManager()->tablesExist(['event_store', 'new_event_store']),
        );
    }

    public function testServiceFactory(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'services' => [
                'app.clock' => static fn (Container $container): FrozenClock => new FrozenClock(
                    $container->get(ClockInterface::class)->now(),
                ),
            ],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(FrozenClock::class, $container->get('app.clock'));
        self::assertSame($container->get('app.clock'), $container->get('app.clock'));
    }

    public function testCreateWithEventFilteredMessageLoader(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'subscription' => ['event_filtered_message_loader' => true],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(EventFilteredStoreMessageLoader::class, $container->get(MessageLoader::class));
    }

    public function testEventFilteredMessageLoaderCanNotBeCombinedWithGapDetection(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'subscription' => ['gap_detection' => true, 'event_filtered_message_loader' => true],
        ];

        $this->expectException(InvalidConfiguration::class);

        Factory::create($configuration);
    }

    public function testCreateWithProjectionBuilder(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'dbal_taggable'],
            'dcb' => true,
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(StoreProjectionBuilder::class, $container->get(ProjectionBuilder::class));
    }

    public function testSubscriptionStreamIsRemovedWithSubscription(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => ['event_emitter' => true],
        ];
        $container = Factory::create($configuration);

        $store = $container->get(Store::class);
        $store->save(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))
                ->withHeader(new StreamNameHeader('subscription_profile')),
        );

        $eventDispatcher = $container->get(Factory::SUBSCRIPTION_EVENT_DISPATCHER_ID);
        self::assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);

        $eventDispatcher->dispatch(new OnSubscriptionRemoved(new Subscription('profile')));

        self::assertSame([], $store->streams());
    }

    public function testSubscriptionStreamIsKeptWithoutEventEmitter(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
        ];
        $container = Factory::create($configuration);

        $store = $container->get(Store::class);
        $store->save(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))
                ->withHeader(new StreamNameHeader('subscription_profile')),
        );

        $eventDispatcher = $container->get(Factory::SUBSCRIPTION_EVENT_DISPATCHER_ID);
        self::assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);

        $eventDispatcher->dispatch(new OnSubscriptionRemoved(new Subscription('profile')));

        self::assertSame(['subscription_profile'], $store->streams());
    }

    public function testEventEmitterCanNotBeCombinedWithReadOnlyStore(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['read_only' => true],
            'subscription' => ['event_emitter' => true],
        ];

        $this->expectException(InvalidConfiguration::class);

        Factory::create($configuration);
    }

    public function testTaggableStoreConnectionUsesPostgreSQLPlatform(): void
    {
        $configuration = [
            'connection' => ['url' => 'pdo-pgsql://user:secret@localhost/app?serverVersion=16'],
            'store' => ['type' => 'dbal_taggable'],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(
            PostgreSQLPlatform::class,
            $container->get(Connection::class)->getDatabasePlatform(),
        );
    }

    public function testStoreMigrationIntoTaggableStoreConnectionUsesPostgreSQLPlatform(): void
    {
        $configuration = [
            'connection' => ['url' => 'pdo-pgsql://user:secret@localhost/app?serverVersion=16'],
            'store' => [
                'migrate_to_new_store' => ['type' => Configuration::STORE_DBAL_TAGGABLE],
            ],
        ];
        $container = Factory::create($configuration);

        self::assertInstanceOf(
            PostgreSQLPlatform::class,
            $container->get(Connection::class)->getDatabasePlatform(),
        );
    }

    public function testStreamStoreConnectionUsesDefaultPlatform(): void
    {
        $configuration = [
            'connection' => ['url' => 'pdo-pgsql://user:secret@localhost/app?serverVersion=16'],
        ];
        $container = Factory::create($configuration);

        self::assertNotInstanceOf(
            PostgreSQLPlatform::class,
            $container->get(Connection::class)->getDatabasePlatform(),
        );
    }

    public function testServicesWithInterfaceIdsFromExternalContainer(): void
    {
        $connection = DriverManager::getConnection((new DsnParser())->parse('sqlite3:///:memory:'));
        $clock = new FrozenClock(new DateTimeImmutable('2020-01-01 00:00:00'));
        $logger = new NullLogger();

        $configuration = [
            'connection' => ['service' => Connection::class],
            'clock' => ['service' => ClockInterface::class],
            'logger' => ['service' => LoggerInterface::class],
        ];
        $container = Factory::create(
            $configuration,
            new ArrayContainer([
                Connection::class => $connection,
                ClockInterface::class => $clock,
                LoggerInterface::class => $logger,
            ]),
        );

        self::assertSame($connection, $container->get(Factory::CONNECTION_ID));
        self::assertSame($connection, $container->get(Connection::class));
        self::assertSame($clock, $container->get(ClockInterface::class));
        self::assertSame($logger, $container->get(LoggerInterface::class));
        self::assertInstanceOf(StreamDoctrineDbalStore::class, $container->get(Store::class));
    }

    public function testRegisterBridgesSkipsServicesOfExternalContainer(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2020-01-01 00:00:00'));
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'clock' => ['service' => 'app.clock'],
        ];
        $container = Factory::create($configuration, new ArrayContainer(['app.clock' => $clock]));

        $services = [];
        Factory::registerBridges($container, static function (string $id, callable $factory) use (&$services): void {
            $services[$id] = $factory();
        });

        self::assertSame($clock, $container->get(ClockInterface::class));
        self::assertArrayNotHasKey(ClockInterface::class, $services);
        self::assertArrayHasKey(Connection::class, $services);
    }

    public function testCustomMessageDecoratorsDecorateTheEventsOfADecision(): void
    {
        $event = new ProfileVisited(ProfileId::fromString('1'));
        $decoratedMessage = Message::create($event)->withHeader(new StreamNameHeader('decorated'));

        $decorator = $this->createMock(MessageDecorator::class);
        $decorator->expects($this->once())->method('__invoke')
            ->with(
                Message::create($event)
                    ->withHeader(new StreamNameHeader('main'))
                    ->withHeader(new TagsHeader([])),
            )
            ->willReturn($decoratedMessage);

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'dcb' => true,
            'causation' => false,
            'opentelemetry' => false,
            'message_decorators' => [$decorator],
        ];
        $container = Factory::create($configuration);

        $container->get(EventAppender::class)->append([$event]);

        self::assertSame(['decorated'], $container->get(Store::class)->streams());
    }

    public function testCustomMessageDecoratorsDecorateTheEmittedEvents(): void
    {
        $emitted = new ProfileVisited(ProfileId::fromString('2'));

        $subscriber = new #[Subscriber('emitting', RunMode::FromBeginning)]
        class ($emitted) {
            public function __construct(
                private readonly ProfileVisited $emitted,
            ) {
            }

            #[Subscribe(ProfileCreated::class)]
            public function onProfileCreated(EventEmitter $emitter): void
            {
                $emitter->emit([$this->emitted]);
            }
        };

        $decorator = $this->createMock(MessageDecorator::class);
        $decorator->expects($this->once())->method('__invoke')
            ->with(Message::create($emitted)->withHeader(new StreamNameHeader('subscription_emitting')))
            ->willReturn(Message::create($emitted)->withHeader(new StreamNameHeader('decorated')));

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => [
                'subscribers' => [$subscriber],
                'store' => ['type' => 'in_memory'],
                'event_emitter' => true,
            ],
            'causation' => false,
            'opentelemetry' => false,
            'message_decorators' => [$decorator],
        ];
        $container = Factory::create($configuration);

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        // events are only emitted by an active subscription, not while booting
        $store = $container->get(Store::class);
        $store->save(
            Message::create(new ProfileCreated(ProfileId::fromString('1'), Email::fromString('info@patchlevel.de')))
                ->withHeader(new StreamNameHeader('profile-1')),
        );

        $engine->execute(new Run());

        self::assertSame(['profile-1', 'decorated'], $store->streams());
    }

    public function testSubscriberMiddlewaresWrapTheSubscribers(): void
    {
        /** @var ArrayObject<int, string> $log */
        $log = new ArrayObject();

        $subscriber = new #[Subscriber('profile', RunMode::FromBeginning)]
        class ($log) {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                $this->log[] = 'subscriber';
            }
        };

        $middleware = new class ($log) implements SubscriberMiddleware {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->log[] = 'object';
                $next();
            }
        };

        $serviceMiddleware = new class ($log) implements SubscriberMiddleware {
            public function __construct(
                private readonly ArrayObject $log,
            ) {
            }

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->log[] = 'service';
                $next();
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => [
                'subscribers' => [$subscriber],
                'store' => ['type' => 'in_memory'],
                'middlewares' => [$middleware, 'app.subscriber_middleware'],
            ],
            'services' => ['app.subscriber_middleware' => $serviceMiddleware],
        ];
        $container = Factory::create($configuration);

        $container->get(Store::class)->save(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))
                ->withHeader(new StreamNameHeader('profile-1')),
        );

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        self::assertSame(['object', 'service', 'subscriber'], $log->getArrayCopy());
    }

    public function testSubscribersCanLookupMessages(): void
    {
        $subscriber = new #[Subscriber('profile', RunMode::FromBeginning)]
        class {
            /** @var list<Message>|null */
            public array|null $messages = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(Lookup $lookup): void
            {
                $this->messages = $lookup->currentStream()->fetchAll()->toList();
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => [
                'subscribers' => [$subscriber],
                'store' => ['type' => 'in_memory'],
            ],
        ];
        $container = Factory::create($configuration);

        $first = new ProfileVisited(ProfileId::fromString('1'));
        $second = new ProfileVisited(ProfileId::fromString('1'));

        $container->get(Store::class)->save(
            Message::create($first)->withHeader(new StreamNameHeader('profile-1')),
            Message::create($second)->withHeader(new StreamNameHeader('profile-1')),
        );

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        // the lookup of the second message finds the first one
        self::assertNotNull($subscriber->messages);
        self::assertCount(1, $subscriber->messages);
        self::assertSame($first, $subscriber->messages[0]->event());
    }

    public function testSubscriberMiddlewaresWrapTheFailedMethod(): void
    {
        $subscriber = new #[Subscriber('profile', RunMode::FromBeginning)]
        #[RetryStrategyName('no_retry')]
        class {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(ProfileVisited $event): void
            {
                throw new RuntimeException('ERROR');
            }

            #[OnFailed]
            public function onFailed(Message $message, Throwable $throwable): void
            {
            }
        };

        $middleware = new class implements SubscriberMiddleware {
            /** @var list<SubscriberCallType> */
            public array $types = [];

            public function handle(SubscriberCall $call, Closure $next): void
            {
                $this->types[] = $call->type;
                $next();
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => [
                'subscribers' => [$subscriber],
                'store' => ['type' => 'in_memory'],
                'middlewares' => [$middleware],
            ],
        ];
        $container = Factory::create($configuration);

        $container->get(Store::class)->save(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))
                ->withHeader(new StreamNameHeader('profile-1')),
        );

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        self::assertSame([SubscriberCallType::Subscribe, SubscriberCallType::Failed], $middleware->types);
    }

    public function testCausationIsAddedToTheEventsOfAnAggregate(): void
    {
        $decorator = new class () implements MessageDecorator {
            public bool $hasContext = false;

            public function __invoke(Message $message): Message
            {
                $this->hasContext = $message->hasHeader(EventIdHeader::class)
                    && $message->hasHeader(CorrelationHeader::class);

                return $message;
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'message_decorators' => [$decorator],
        ];
        $container = Factory::create($configuration);

        $scope = $container->get(CausationContext::class)->enter(Cause::external('k', 'request'));
        $message = $container->get(MessageDecorator::class)(
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
        );
        $scope->close();

        self::assertInstanceOf(ChainContextPropagator::class, $container->get(ContextPropagator::class));
        self::assertTrue($message->hasHeader(EventIdHeader::class));
        self::assertEquals(new CorrelationHeader('k'), $message->header(CorrelationHeader::class));
        self::assertEquals(
            new CausationHeader('k', CauseType::External, 'request'),
            $message->header(CausationHeader::class),
        );
        self::assertTrue($decorator->hasContext);
    }

    public function testCausationIsAddedToTheEventsOfADecision(): void
    {
        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'dcb' => true,
        ];
        $container = Factory::create($configuration);

        $scope = $container->get(CausationContext::class)->enter(Cause::external('k', 'request'));
        $container->get(EventAppender::class)->append([new ProfileVisited(ProfileId::fromString('1'))]);
        $scope->close();

        $messages = $container->get(Store::class)->load()->toList();

        self::assertCount(1, $messages);
        self::assertEquals(new CorrelationHeader('k'), $messages[0]->header(CorrelationHeader::class));
        self::assertEquals(
            new CausationHeader('k', CauseType::External, 'request'),
            $messages[0]->header(CausationHeader::class),
        );
    }

    public function testTheProcessedEventIsTheCauseOfTheEmittedEvents(): void
    {
        $subscriber = new #[Subscriber('emitting', RunMode::FromBeginning)]
        class () {
            #[Subscribe(ProfileCreated::class)]
            public function onProfileCreated(EventEmitter $emitter): void
            {
                $emitter->emit([new ProfileVisited(ProfileId::fromString('2'))]);
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => [
                'subscribers' => [$subscriber],
                'store' => ['type' => 'in_memory'],
                'event_emitter' => true,
            ],
        ];
        $container = Factory::create($configuration);

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        $store = $container->get(Store::class);
        $store->save(
            Message::create(new ProfileCreated(ProfileId::fromString('1'), Email::fromString('info@patchlevel.de')))
                ->withHeader(new StreamNameHeader('profile-1'))
                ->withHeader(new EventIdHeader('e1'))
                ->withHeader(new CorrelationHeader('k')),
        );

        $engine->execute(new Run());

        $messages = $store->load()->toList();

        self::assertCount(2, $messages);
        self::assertEquals(new CorrelationHeader('k'), $messages[1]->header(CorrelationHeader::class));
        self::assertEquals(
            new CausationHeader('e1', CauseType::Event, null, 'emitting'),
            $messages[1]->header(CausationHeader::class),
        );
        self::assertNull($container->get(CausationContext::class)->current());
    }

    public function testARetriedCommandKeepsItsId(): void
    {
        $handler = new class () {
            public CausationContext|null $context = null;

            /** @var list<Cause|null> */
            public array $causes = [];

            #[Handle]
            public function handle(CreateProfile $command): void
            {
                $this->causes[] = $this->context?->current();

                if (count($this->causes) === 1) {
                    throw new AggregateOutdated(Profile::class, $command->id);
                }
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'command_bus' => ['handlers' => [$handler]],
        ];
        $container = Factory::create($configuration);
        $handler->context = $container->get(CausationContext::class);

        $command = new CreateProfile(ProfileId::fromString('1'), 'John');
        $container->get(CommandBus::class)->dispatch($command);

        self::assertCount(2, $handler->causes);
        self::assertInstanceOf(Cause::class, $handler->causes[0]);
        self::assertSame($handler->causes[0], $handler->causes[1]);
        self::assertTrue($handler->causes[0]->isFor($command));
        self::assertNull($handler->causes[0]->parent);
    }

    public function testCausationCommandBusWithoutInstantRetry(): void
    {
        $handler = new class () {
            public CausationContext|null $context = null;
            public Cause|null $cause = null;

            #[Handle]
            public function handle(CreateProfile $command): void
            {
                $this->cause = $this->context?->current();
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'command_bus' => ['handlers' => [$handler], 'instant_retry' => false],
        ];
        $container = Factory::create($configuration);
        $handler->context = $container->get(CausationContext::class);

        $command = new CreateProfile(ProfileId::fromString('1'), 'John');
        $container->get(CommandBus::class)->dispatch($command);

        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertFalse($container->has(InstantRetryCommandBus::class));
        self::assertTrue($handler->cause?->isFor($command));
    }

    public function testTheConsumedEventIsTheCauseForTheListenersOfTheEventBus(): void
    {
        $listener = new class () {
            public CausationContext|null $context = null;
            public Cause|null $cause = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(Message $message): void
            {
                $this->cause = $this->context?->current();
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'event_bus' => ['listeners' => [$listener]],
        ];
        $container = Factory::create($configuration);
        $listener->context = $container->get(CausationContext::class);

        $container->get(EventBus::class)->dispatch(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))->withHeader(new EventIdHeader('e1')),
        );

        self::assertSame('e1', $listener->cause?->id);
        self::assertSame(CauseType::Event, $listener->cause->type);
        self::assertSame('event_bus', $listener->cause->handler);
    }

    public function testCausationCanBeDisabled(): void
    {
        $subscriber = new #[Subscriber('profile', RunMode::FromBeginning)]
        class () {
            public int $called = 0;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(): void
            {
                $this->called++;
            }
        };

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'event_bus' => true,
            'subscription' => ['subscribers' => [$subscriber], 'store' => ['type' => 'in_memory']],
            'causation' => false,
            'opentelemetry' => false,
        ];
        $container = Factory::create($configuration);

        $message = $container->get(MessageDecorator::class)(
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
        );

        $container->get(Store::class)->save($message->withHeader(new StreamNameHeader('profile-1')));

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        self::assertSame([], $message->headers());
        self::assertSame(1, $subscriber->called);
        self::assertFalse($container->has(CausationContext::class));
        self::assertFalse($container->has(ContextPropagator::class));
        self::assertFalse($container->has(ContextDecorator::class));
        self::assertInstanceOf(InstantRetryCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(DefaultConsumer::class, $container->get(Consumer::class));
    }

    public function testCustomContextPropagators(): void
    {
        $tags = new TagsHeader(['tenant']);

        $propagator = $this->createMock(ContextPropagator::class);
        $propagator->expects($this->once())->method('inject')->with()->willReturn([$tags]);

        $servicePropagator = $this->createMock(ContextPropagator::class);
        $servicePropagator->expects($this->once())->method('inject')->with()->willReturn([]);

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'context_propagators' => [$propagator, 'app.propagator'],
            'services' => ['app.propagator' => $servicePropagator],
        ];
        $container = Factory::create($configuration);

        $scope = $container->get(CausationContext::class)->enter(Cause::external('k', 'request'));
        $message = $container->get(MessageDecorator::class)(
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
        );
        $scope->close();

        self::assertEquals(new CorrelationHeader('k'), $message->header(CorrelationHeader::class));
        self::assertSame($tags, $message->header(TagsHeader::class));
    }

    public function testCustomContextPropagatorsWithoutCausation(): void
    {
        $tags = new TagsHeader(['tenant']);

        $propagator = $this->createMock(ContextPropagator::class);
        $propagator->expects($this->once())->method('inject')->with()->willReturn([$tags]);

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'causation' => false,
            'context_propagators' => [$propagator],
        ];
        $container = Factory::create($configuration);

        $message = $container->get(MessageDecorator::class)(
            Message::create(new ProfileVisited(ProfileId::fromString('1'))),
        );

        self::assertFalse($container->has(CausationContext::class));
        self::assertInstanceOf(ChainContextPropagator::class, $container->get(ContextPropagator::class));
        self::assertTrue($message->hasHeader(EventIdHeader::class));
        self::assertSame($tags, $message->header(TagsHeader::class));
        self::assertCount(2, $message->headers());
    }

    public function testCommandsAreTraced(): void
    {
        $handler = new class () {
            public int $called = 0;

            #[Handle]
            public function handle(CreateProfile $command): void
            {
                $this->called++;

                if ($this->called === 1) {
                    throw new AggregateOutdated(Profile::class, $command->id);
                }
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'command_bus' => ['handlers' => [$handler]],
            'opentelemetry' => ['tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $scope = $container->get(CausationContext::class)->enter(Cause::external('k', 'request'));
        $container->get(CommandBus::class)->dispatch(new CreateProfile(ProfileId::fromString('1'), 'John'));
        $scope->close();

        self::assertInstanceOf(CausationCommandBus::class, $container->get(CommandBus::class));
        self::assertSame(2, $handler->called);
        self::assertCount(1, $provider->spans);
        self::assertSame('command CreateProfile', $provider->spans[0]->name);
        self::assertSame('k', $provider->spans[0]->attributes['patchlevel.correlation_id']);
        self::assertArrayHasKey('patchlevel.message.id', $provider->spans[0]->attributes);
    }

    public function testCommandsAreTracedWithoutCausation(): void
    {
        $handler = new class () {
            #[Handle]
            public function handle(CreateProfile $command): void
            {
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'command_bus' => ['handlers' => [$handler]],
            'causation' => false,
            'opentelemetry' => ['tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $container->get(CommandBus::class)->dispatch(new CreateProfile(ProfileId::fromString('1'), 'John'));

        self::assertInstanceOf(TracingCommandBus::class, $container->get(CommandBus::class));
        self::assertInstanceOf(ChainContextPropagator::class, $container->get(ContextPropagator::class));
        self::assertCount(1, $provider->spans);
        self::assertSame(['patchlevel.command.class' => CreateProfile::class], $provider->spans[0]->attributes);
    }

    public function testTheActiveTraceIsAddedToTheEvents(): void
    {
        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
        ];
        $container = Factory::create($configuration);

        $scope = $provider->getTracer('test')->spanBuilder('request')->startSpan()->activate();

        try {
            $message = $container->get(MessageDecorator::class)(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
            );
        } finally {
            $scope->detach();
        }

        self::assertEquals(
            new TraceHeader('00-00000000000000000000000000000001-0000000000000001-01'),
            $message->header(TraceHeader::class),
        );
    }

    public function testSubscribersAreTracedByTheConfiguredTraceParent(): void
    {
        $processor = new #[Processor('mailer')]
        class () {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(): void
            {
            }
        };

        $projector = new #[Projector('profile')]
        class () {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(): void
            {
            }
        };

        $silent = new #[Subscriber('silent', RunMode::FromBeginning, 'audit')]
        class () {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(): void
            {
            }
        };

        $linked = new #[Subscriber('linked', RunMode::FromBeginning, 'audit')]
        class () {
            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(): void
            {
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'subscription' => [
                'subscribers' => [$processor, $projector, $silent, $linked],
                'store' => ['type' => 'in_memory'],
            ],
            'opentelemetry' => [
                'tracer_provider' => 'app.tracer_provider',
                'trace_parent' => [
                    'default' => 'child',
                    'groups' => ['audit' => 'none', 'processor' => 'link', 'projector' => 'child'],
                    'subscribers' => ['linked' => 'link', 'mailer' => 'child'],
                ],
            ],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        $container->get(Store::class)->save(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))
                ->withHeader(new StreamNameHeader('profile-1'))
                ->withHeader(new TraceHeader('00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01')),
        );

        $engine->execute(new Run());

        $spans = [];

        foreach ($provider->spans as $span) {
            $spans[$span->name] = [$span->parent?->getSpanId(), count($span->links)];
        }

        self::assertSame(
            [
                'mailer process ProfileVisited' => ['b7ad6b7169203331', 0],
                'profile process ProfileVisited' => ['b7ad6b7169203331', 0],
                'linked process ProfileVisited' => [null, 1],
            ],
            $spans,
        );
    }

    public function testTheListenersOfTheEventBusAreTraced(): void
    {
        $listener = new class () {
            public CausationContext|null $context = null;
            public Cause|null $cause = null;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(Message $message): void
            {
                $this->cause = $this->context?->current();
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'event_bus' => ['listeners' => [$listener]],
            'opentelemetry' => ['tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);
        $listener->context = $container->get(CausationContext::class);

        $container->get(EventBus::class)->dispatch(
            Message::create(new ProfileVisited(ProfileId::fromString('1')))->withHeader(new EventIdHeader('e1')),
        );

        self::assertInstanceOf(CausationConsumer::class, $container->get(Consumer::class));
        self::assertSame('e1', $listener->cause?->id);
        self::assertCount(1, $provider->spans);
        self::assertSame('event_bus consume ProfileVisited', $provider->spans[0]->name);
    }

    public function testOpenTelemetryCanBeDisabled(): void
    {
        $handler = new class () {
            #[Handle]
            public function handle(CreateProfile $command): void
            {
            }
        };

        $subscriber = new #[Processor('mailer')]
        class () {
            public int $called = 0;

            #[Subscribe(ProfileVisited::class)]
            public function onProfileVisited(): void
            {
                $this->called++;
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'command_bus' => ['handlers' => [$handler]],
            'event_bus' => true,
            'subscription' => ['subscribers' => [$subscriber], 'store' => ['type' => 'in_memory']],
            'opentelemetry' => ['enabled' => false, 'tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $scope = $provider->getTracer('test')->spanBuilder('request')->startSpan()->activate();

        try {
            $message = $container->get(MessageDecorator::class)(
                Message::create(new ProfileVisited(ProfileId::fromString('1'))),
            );

            $container->get(CommandBus::class)->dispatch(new CreateProfile(ProfileId::fromString('1'), 'John'));
            $container->get(EventBus::class)->dispatch($message);

            $engine = $container->get(SubscriptionEngine::class);
            $engine->execute(new Setup());
            $engine->execute(new Boot());

            $container->get(Store::class)->save($message->withHeader(new StreamNameHeader('profile-1')));
            $engine->execute(new Run());
        } finally {
            $scope->detach();
        }

        self::assertFalse($message->hasHeader(TraceHeader::class));
        self::assertTrue($message->hasHeader(EventIdHeader::class));
        self::assertSame(1, $subscriber->called);
        self::assertCount(1, $provider->spans);
        self::assertFalse($container->has(TracingCommandBus::class));
        self::assertFalse($container->has(TracingConsumer::class));
        self::assertInstanceOf(SyncQueryBus::class, $container->get(QueryBus::class));
        self::assertInstanceOf(DefaultRepositoryManager::class, $container->get(RepositoryManager::class));
    }

    public function testQueriesAreTraced(): void
    {
        $handler = new class () {
            #[Answer]
            public function answer(QueryProfile $query): string
            {
                return 'found';
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'query_bus' => ['handlers' => [$handler]],
            'opentelemetry' => ['tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $result = $container->get(QueryBus::class)->dispatch(new QueryProfile(ProfileId::fromString('1')));

        self::assertSame('found', $result);
        self::assertCount(1, $provider->spans);
        self::assertSame('query QueryProfile', $provider->spans[0]->name);
    }

    public function testAggregatesAreTracedInsideOfTheSyncSubscriptions(): void
    {
        $subscriber = new #[Processor('mailer')]
        class () {
            #[Subscribe(ProfileCreated::class)]
            public function onProfileCreated(): void
            {
            }
        };

        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'aggregates' => [__DIR__ . '/../Fixture'],
            'subscription' => [
                'subscribers' => [$subscriber],
                'store' => ['type' => 'in_memory'],
                'sync' => true,
            ],
            'opentelemetry' => ['tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $engine = $container->get(SubscriptionEngine::class);
        $engine->execute(new Setup());
        $engine->execute(new Boot());

        $repository = $container->get(RepositoryManager::class)->get(Profile::class);
        $repository->save(Profile::createProfile(ProfileId::fromString('1'), Email::fromString('hallo@patchlevel.de')));
        $repository->load(ProfileId::fromString('1'));

        self::assertInstanceOf(
            RunSubscriptionEngineRepositoryManager::class,
            $container->get(RepositoryManager::class),
        );
        self::assertCount(3, $provider->spans);
        self::assertSame('aggregate profile save', $provider->spans[0]->name);
        self::assertTrue($provider->spans[0]->ended);
        self::assertSame('1', $provider->spans[0]->attributes['patchlevel.aggregate.id']);
        // the subscriber runs after the save, its parent comes from the event
        self::assertSame('mailer process ProfileCreated', $provider->spans[1]->name);
        self::assertSame($provider->spans[0]->getContext()->getSpanId(), $provider->spans[1]->parent?->getSpanId());
        self::assertSame('aggregate profile load', $provider->spans[2]->name);
    }

    public function testTheAppendOfADecisionIsTraced(): void
    {
        $provider = new RecordingTracerProvider();

        $configuration = [
            'connection' => ['url' => 'sqlite3:///:memory:'],
            'store' => ['type' => 'in_memory'],
            'dcb' => true,
            'opentelemetry' => ['tracer_provider' => 'app.tracer_provider'],
            'services' => ['app.tracer_provider' => $provider],
        ];
        $container = Factory::create($configuration);

        $container->get(EventAppender::class)->append([new ProfileVisited(ProfileId::fromString('1'))]);

        $messages = $container->get(Store::class)->load()->toList();

        self::assertCount(1, $provider->spans);
        self::assertSame('decision append', $provider->spans[0]->name);
        self::assertCount(1, $messages);
        self::assertEquals(
            new TraceHeader('00-00000000000000000000000000000001-0000000000000001-01'),
            $messages[0]->header(TraceHeader::class),
        );
    }
}
