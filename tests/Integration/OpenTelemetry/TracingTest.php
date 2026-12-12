<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\OpenTelemetry;

use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Container\Container;
use Patchlevel\EventSourcing\Container\Factory;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;
use Patchlevel\EventSourcing\Schema\SchemaDirector;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Tests\DbalManager;
use Patchlevel\EventSourcing\Tests\Integration\BasicImplementation\ProfileId;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Command\PlaceOrder;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\ConfirmationSent;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\OrderPlaced;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\PaymentRequested;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\StockReserved;
use Patchlevel\EventSourcing\Tests\Integration\Causation\InventoryProcessor;
use Patchlevel\EventSourcing\Tests\Integration\Causation\MailerProcessor;
use Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry\RecordingTracerProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function explode;
use function sort;
use function sprintf;

#[CoversNothing]
final class TracingTest extends TestCase
{
    private Connection $connection;

    public function setUp(): void
    {
        $this->connection = DbalManager::createConnection();
    }

    public function tearDown(): void
    {
        $this->connection->close();
    }

    public function testTheTraceIsTheSameWhetherTheSubscribersRunSyncOrAsync(): void
    {
        $traces = [];

        foreach (['sync' => true, 'async' => false] as $mode => $sync) {
            $provider = new RecordingTracerProvider();

            $container = Factory::create([
                'connection' => ['service' => Connection::class],
                'aggregates' => [__DIR__ . '/../Causation'],
                'events' => [__DIR__ . '/../Causation/Events'],
                'subscription' => [
                    'subscribers' => ['mailer', new InventoryProcessor()],
                    'event_emitter' => true,
                    'sync' => ['enabled' => $sync, 'throw_on_error' => true],
                ],
                'opentelemetry' => ['tracer_provider' => 'tracer_provider'],
                'services' => [
                    Connection::class => $this->connection,
                    'tracer_provider' => $provider,
                    'mailer' => static fn (Container $container): MailerProcessor => new MailerProcessor($container),
                ],
            ]);

            $schemaDirector = $container->get(SchemaDirector::class);
            $schemaDirector->drop();
            $schemaDirector->create();

            $engine = $container->get(SubscriptionEngine::class);
            $engine->execute(new Setup(skipBooting: true));

            $request = $provider->getTracer('test')->spanBuilder('request')->startSpan();
            $scope = $request->activate();

            try {
                $container->get(CommandBus::class)->dispatch(new PlaceOrder(ProfileId::generate()));
            } finally {
                $scope->detach();
                $request->end();
            }

            if (!$sync) {
                $engine->execute(new Run());
                $engine->execute(new Run());
            }

            $names = [];

            foreach ($provider->spans as $span) {
                $names[$span->getContext()->getSpanId()] = $span->name;
            }

            $spans = [];

            foreach ($provider->spans as $span) {
                self::assertTrue($span->ended);
                self::assertSame($request->getContext()->getTraceId(), $span->getContext()->getTraceId());

                $spans[] = sprintf(
                    '%s < %s',
                    $span->name,
                    $span->parent ? $names[$span->parent->getSpanId()] : 'none',
                );
            }

            sort($spans);

            $events = [];

            foreach ($container->get(Store::class)->load() as $message) {
                $events[$message->event()::class] = $names[explode('-', $message->header(TraceHeader::class)->traceparent)[2]];
            }

            $traces[$mode] = ['spans' => $spans, 'events' => $events];
        }

        $expected = [
            'spans' => [
                'aggregate order load < command SendConfirmation',
                'aggregate order save < command PlaceOrder',
                'aggregate order save < command SendConfirmation',
                'command PlaceOrder < request',
                'command SendConfirmation < mailer process OrderPlaced',
                // the save recorded the events, so its span is the parent of the processors
                'inventory process PaymentRequested < aggregate order save',
                'mailer process OrderPlaced < aggregate order save',
                'request < none',
            ],
            'events' => [
                OrderPlaced::class => 'aggregate order save',
                PaymentRequested::class => 'aggregate order save',
                ConfirmationSent::class => 'aggregate order save',
                StockReserved::class => 'inventory process PaymentRequested',
            ],
        ];

        self::assertEquals($expected['spans'], $traces['sync']['spans']);
        self::assertEquals($expected['spans'], $traces['async']['spans']);
        self::assertEquals($expected['events'], $traces['sync']['events']);
        self::assertEquals($expected['events'], $traces['async']['events']);
    }
}
