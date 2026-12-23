<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Ramsey\Uuid\Uuid;

/**
 * Adds the correlation and the cause to a message. The event id is assigned here already and not by the store, so
 * everything that gets the message before it is stored (e.g. the event bus) knows the id as well.
 */
final class CausationDecorator implements MessageDecorator
{
    public function __construct(
        private readonly CausationContext $context,
    ) {
    }

    public function __invoke(Message $message): Message
    {
        if (!$message->hasHeader(EventIdHeader::class)) {
            $message = $message->withHeader(new EventIdHeader(Uuid::uuid7()->toString()));
        }

        $cause = $this->context->current();

        if (!$cause) {
            return $message;
        }

        return $message
            ->withHeader($cause->correlationHeader())
            ->withHeader($cause->causationHeader());
    }
}
