<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\EventBus;

use LogicException;
use Patchlevel\EventSourcing\Attribute\Subscribe;
use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\EventBus\DefaultEventBus;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\Email;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\NameChanged;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileCreated;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileVisited;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

#[CoversClass(DefaultEventBus::class)]
final class DefaultEventBusTest extends TestCase
{
    public function testDispatchEvent(): void
    {
        $message = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $consumer = $this->createMock(Consumer::class);
        $consumer->expects($this->atLeastOnce())->method('consume')->with($message);

        $eventBus = new DefaultEventBus($consumer);
        $eventBus->dispatch($message);
    }

    public function testDispatchMultipleMessages(): void
    {
        $message1 = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $message2 = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $consumer = $this->createMock(Consumer::class);
        $consumer->expects($this->atLeastOnce())->method('consume')->with($message1);
        $consumer->expects($this->atLeastOnce())->method('consume')->with($message2);

        $eventBus = new DefaultEventBus($consumer);
        $eventBus->dispatch($message1, $message2);
    }

    public function testMultipleMessagesAddingNewEventInListener(): void
    {
        $messageA = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $messageB = new Message(
            new ProfileVisited(
                ProfileId::fromString('1'),
            ),
        );

        $messageC = new Message(
            new NameChanged(
                'name',
            ),
        );

        $consumer = $this->createMock(Consumer::class);
        $eventBus = new DefaultEventBus($consumer);

        $consumer->expects($this->exactly(3))->method('consume')->willReturnCallback(
            static fn (Message $message) => match ($message) {
                $messageA => $eventBus->dispatch($messageC),
                $messageB => true,
                $messageC => true,
                default => throw new LogicException('Unmatched case!'),
            },
        );

        $eventBus->dispatch($messageA, $messageB);
    }

    public function testNestedDispatchIsQueued(): void
    {
        $messageA = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $messageB = new Message(new ProfileVisited(ProfileId::fromString('1')));
        $messageC = new Message(new NameChanged('name'));

        $consumer = new class implements Consumer {
            public DefaultEventBus|null $eventBus = null;
            public Message|null $nested = null;

            /** @var list<string> */
            public array $calls = [];

            public function consume(Message $message): void
            {
                $this->calls[] = 'begin ' . $message->event()::class;

                if ($message->event() instanceof ProfileCreated && $this->nested !== null) {
                    $this->eventBus?->dispatch($this->nested);
                }

                $this->calls[] = 'end ' . $message->event()::class;
            }
        };

        $eventBus = new DefaultEventBus($consumer);
        $consumer->eventBus = $eventBus;
        $consumer->nested = $messageC;

        $eventBus->dispatch($messageA, $messageB);

        self::assertSame(
            [
                'begin ' . ProfileCreated::class,
                'end ' . ProfileCreated::class,
                'begin ' . ProfileVisited::class,
                'end ' . ProfileVisited::class,
                'begin ' . NameChanged::class,
                'end ' . NameChanged::class,
            ],
            $consumer->calls,
        );
    }

    public function testDispatchAgainAfterProcessing(): void
    {
        $message1 = new Message(new ProfileVisited(ProfileId::fromString('1')));
        $message2 = new Message(new NameChanged('name'));

        $consumer = new class implements Consumer {
            /** @var list<Message> */
            public array $messages = [];

            public function consume(Message $message): void
            {
                $this->messages[] = $message;
            }
        };

        $eventBus = new DefaultEventBus($consumer);
        $eventBus->dispatch($message1);
        $eventBus->dispatch($message2);

        self::assertSame([$message1, $message2], $consumer->messages);
    }

    public function testDispatchAgainAfterError(): void
    {
        $message1 = new Message(new ProfileVisited(ProfileId::fromString('1')));
        $message2 = new Message(new NameChanged('name'));

        $consumer = new class implements Consumer {
            /** @var list<Message> */
            public array $messages = [];

            public function consume(Message $message): void
            {
                if ($message->event() instanceof ProfileVisited) {
                    throw new RuntimeException('ERROR');
                }

                $this->messages[] = $message;
            }
        };

        $eventBus = new DefaultEventBus($consumer);

        try {
            $eventBus->dispatch($message1);
            self::fail('exception expected');
        } catch (RuntimeException $exception) {
            self::assertSame('ERROR', $exception->getMessage());
        }

        $eventBus->dispatch($message2);

        self::assertSame([$message2], $consumer->messages);
    }

    public function testLogging(): void
    {
        $messageA = new Message(new ProfileVisited(ProfileId::fromString('1')));
        $messageB = new Message(new NameChanged('name'));

        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, string}> */
            public array $records = [];

            /** @param mixed[] $context */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string)$message];
            }
        };

        $consumer = new class implements Consumer {
            public DefaultEventBus|null $eventBus = null;
            public Message|null $nested = null;

            public function consume(Message $message): void
            {
                if (!$message->event() instanceof ProfileVisited || $this->nested === null) {
                    return;
                }

                $this->eventBus?->dispatch($this->nested);
            }
        };

        $eventBus = new DefaultEventBus($consumer, $logger);
        $consumer->eventBus = $eventBus;
        $consumer->nested = $messageB;

        $eventBus->dispatch($messageA);

        self::assertSame(
            [
                ['debug', 'EventBus: Add message "' . ProfileVisited::class . '" to queue.'],
                ['debug', 'EventBus: Start processing queue.'],
                ['debug', 'EventBus: Add message "' . NameChanged::class . '" to queue.'],
                ['debug', 'EventBus: Is already processing, dont start new processing.'],
                ['debug', 'EventBus: Finished processing queue.'],
            ],
            $logger->records,
        );
    }

    public function testCreate(): void
    {
        $message = new Message(
            new ProfileCreated(
                ProfileId::fromString('1'),
                Email::fromString('info@patchlevel.de'),
            ),
        );

        $listener = new class implements Consumer {
            public Message|null $message = null;

            #[Subscribe(ProfileCreated::class)]
            public function consume(Message $message): void
            {
                $this->message = $message;
            }
        };

        $eventBus = DefaultEventBus::create([$listener]);
        $eventBus->dispatch($message);

        self::assertSame($message, $listener->message);
    }
}
