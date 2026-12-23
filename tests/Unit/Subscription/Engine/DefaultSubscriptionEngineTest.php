<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Subscription\Engine;

use Patchlevel\EventSourcing\Store\InMemoryStore;
use Patchlevel\EventSourcing\Subscription\Engine\Command\Run;
use Patchlevel\EventSourcing\Subscription\Engine\DefaultSubscriptionEngine;
use Patchlevel\EventSourcing\Subscription\Engine\StoreMessageLoader;
use Patchlevel\EventSourcing\Subscription\Store\InMemorySubscriptionStore;
use Patchlevel\EventSourcing\Subscription\Subscriber\MetadataSubscriberAccessorRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(DefaultSubscriptionEngine::class)]
final class DefaultSubscriptionEngineTest extends TestCase
{
    public function testRunningWithoutSubscriptionsLogsOnlyDebug(): void
    {
        $debugMessages = [];

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');
        $logger
            ->method('debug')
            ->willReturnCallback(static function (string $message) use (&$debugMessages): void {
                $debugMessages[] = $message;
            });

        $engine = new DefaultSubscriptionEngine(
            new StoreMessageLoader(new InMemoryStore()),
            new InMemorySubscriptionStore(),
            new MetadataSubscriberAccessorRepository([]),
            logger: $logger,
        );

        $engine->execute(new Run());

        self::assertContains('Subscription Engine: ' . Run::class . ' command received.', $debugMessages);
        self::assertContains('Subscription Engine: ' . Run::class . ' command processed.', $debugMessages);
    }
}
