<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Causation;

use Doctrine\DBAL\Connection;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\CommandBus\CommandBus;
use Patchlevel\EventSourcing\Container\Container;
use Patchlevel\EventSourcing\Container\Factory;
use Patchlevel\EventSourcing\Schema\SchemaDirector;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Store\Store;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Setup;
use Patchlevel\EventSourcing\Subscription\Engine\SubscriptionEngine;
use Patchlevel\EventSourcing\Tests\DbalManager;
use Patchlevel\EventSourcing\Tests\Integration\BasicImplementation\ProfileId;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Command\PlaceOrder;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Command\SendConfirmation;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\ConfirmationSent;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\OrderPlaced;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\PaymentRequested;
use Patchlevel\EventSourcing\Tests\Integration\Causation\Events\StockReserved;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class CausationTest extends TestCase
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

    public function testTheFlowIsTheSameWhetherTheSubscribersRunSyncOrAsync(): void
    {
        $flows = [];

        foreach (['sync' => true, 'async' => false] as $mode => $sync) {
            $container = Factory::create([
                'connection' => ['service' => Connection::class],
                'aggregates' => [__DIR__],
                'events' => [__DIR__ . '/Events'],
                'subscription' => [
                    'subscribers' => ['mailer', new InventoryProcessor()],
                    'event_emitter' => true,
                    'sync' => ['enabled' => $sync, 'throw_on_error' => true],
                ],
                'services' => [
                    Connection::class => $this->connection,
                    'mailer' => static fn (Container $container): MailerProcessor => new MailerProcessor($container),
                ],
            ]);

            $schemaDirector = $container->get(SchemaDirector::class);
            $schemaDirector->drop();
            $schemaDirector->create();

            $engine = $container->get(SubscriptionEngine::class);
            $engine->execute(new Setup(skipBooting: true));

            $scope = $container->get(CausationContext::class)->enter(Cause::external('request-id', 'POST /orders'));
            $container->get(CommandBus::class)->dispatch(new PlaceOrder(ProfileId::generate()));
            $scope->close();

            self::assertNull($container->get(CausationContext::class)->current());

            if (!$sync) {
                $engine->execute(new Run());
                $engine->execute(new Run());
            }

            $messages = $container->get(Store::class)->load()->toList();

            $names = ['request-id' => 'POST /orders'];

            foreach ($messages as $message) {
                $names[$message->header(EventIdHeader::class)->eventId] = $message->event()::class;
            }

            $flow = [];

            foreach ($messages as $message) {
                $chain = [];
                $causation = $message->header(CausationHeader::class);

                while ($causation) {
                    $chain[] = [
                        $causation->type->value,
                        $causation->name ?? $names[$causation->id],
                        $causation->handler,
                    ];
                    $causation = $causation->parent;
                }

                $flow[$message->event()::class] = [
                    'correlation' => $message->header(CorrelationHeader::class)->id,
                    'causation' => $chain,
                ];
            }

            $flows[$mode] = $flow;
        }

        $expected = [
            OrderPlaced::class => [
                'correlation' => 'request-id',
                'causation' => [
                    ['command', PlaceOrder::class, null],
                    ['external', 'POST /orders', null],
                ],
            ],
            PaymentRequested::class => [
                'correlation' => 'request-id',
                'causation' => [
                    ['command', PlaceOrder::class, null],
                    ['external', 'POST /orders', null],
                ],
            ],
            ConfirmationSent::class => [
                'correlation' => 'request-id',
                'causation' => [
                    ['command', SendConfirmation::class, null],
                    ['event', OrderPlaced::class, 'mailer'],
                ],
            ],
            StockReserved::class => [
                'correlation' => 'request-id',
                'causation' => [
                    ['event', PaymentRequested::class, 'inventory'],
                ],
            ],
        ];

        self::assertEquals($expected, $flows['sync']);
        self::assertEquals($expected, $flows['async']);
    }
}
