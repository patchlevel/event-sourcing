<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Patchlevel\EventSourcing\EventBus\Consumer;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;

/** Makes the consumed event the cause of everything the listeners of the event bus do with it. */
final class CausationConsumer implements Consumer
{
    public const HANDLER = 'event_bus';

    public function __construct(
        private readonly Consumer $consumer,
        private readonly CausationContext $context,
    ) {
    }

    public function consume(Message $message): void
    {
        if (!$message->hasHeader(EventIdHeader::class)) {
            $this->consumer->consume($message);

            return;
        }

        $this->context->run(
            Cause::event($message, self::HANDLER),
            function () use ($message): void {
                $this->consumer->consume($message);
            },
        );
    }
}
