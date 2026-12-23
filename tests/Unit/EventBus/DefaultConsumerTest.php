<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\EventBus;

use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\EventBus\DefaultConsumer;
use Patchlevel\EventSourcing\EventBus\ListenerDescriptor;
use Patchlevel\EventSourcing\EventBus\ListenerProvider;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Email;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

#[CoversClass(DefaultConsumer::class)]
final class DefaultConsumerTest extends TestCase
{
    public function testConsumeEvent(): void
    {
        $listener = new class {
            public Message|null $message = null;

            public function __invoke(Message $message): void
            {
                $this->message = $message;
            }
        };

        $message = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $descriptor = new ListenerDescriptor($listener->__invoke(...));

        $provider = $this->createMock(ListenerProvider::class);
        $provider
            ->expects($this->once())
            ->method('listenersForEvent')
            ->with(ProfileCreated::class)
            ->willReturn([$descriptor]);

        $eventBus = new DefaultConsumer($provider, $logger);
        $eventBus->consume($message);

        self::assertSame($message, $listener->message);
        self::assertContains(
            ['debug', 'EventBus: Consume message "' . ProfileCreated::class . '".'],
            $logger->records,
        );
        self::assertContains(
            [
                'info',
                'EventBus: Listener "' . $descriptor->name() . '" consume message with event "' . ProfileCreated::class . '".',
            ],
            $logger->records,
        );
    }

    public function testConsumeWithSubscribe(): void
    {
        $listener = new class {
            public Message|null $message = null;

            #[Subscribe(ProfileCreated::class)]
            public function __invoke(Message $message): void
            {
                $this->message = $message;
            }
        };

        $message = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $eventBus = DefaultConsumer::create([$listener]);
        $eventBus->consume($message);

        self::assertSame($message, $listener->message);
    }
}
