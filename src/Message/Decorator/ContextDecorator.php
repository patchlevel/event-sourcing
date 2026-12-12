<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Decorator;

use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Context\IdGenerator;
use Patchlevel\EventSourcing\Message\Context\Uuid7IdGenerator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;

/**
 * Adds the current context to a message. The event id is assigned here already and not by the store, so everything
 * that gets the message before it is stored (e.g. the event bus) knows the id as well.
 */
final class ContextDecorator implements MessageDecorator
{
    public function __construct(
        private readonly ContextPropagator $propagator,
        private readonly IdGenerator $idGenerator = new Uuid7IdGenerator(),
    ) {
    }

    public function __invoke(Message $message): Message
    {
        if (!$message->hasHeader(EventIdHeader::class)) {
            $message = $message->withHeader(new EventIdHeader($this->idGenerator->generate()));
        }

        foreach ($this->propagator->inject() as $header) {
            $message = $message->withHeader($header);
        }

        return $message;
    }
}
