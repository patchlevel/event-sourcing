<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;

/**
 * What causes the messages that are created right now. The chain of parents ends at the first persisted cause (an
 * event) or at the external root, everything above an event is found in the store.
 *
 * @immutable
 */
final class Cause
{
    private function __construct(
        public readonly string $correlationId,
        public readonly string $id,
        public readonly CauseType $type,
        public readonly string|null $name = null,
        public readonly string|null $handler = null,
        public readonly self|null $parent = null,
        private readonly object|null $subject = null,
    ) {
    }

    /**
     * The root of a flow, e.g. a request or a console command. Its id is the correlation id of the flow.
     *
     * @param string $name what triggered the flow, e.g. the name of the route. Never a value with personal data.
     */
    public static function external(string $id, string $name): self
    {
        return new self($id, $id, CauseType::External, $name);
    }

    /** A command without a parent is the root of a flow, its id is the correlation id then. */
    public static function command(object $command, string $id, self|null $parent = null): self
    {
        return new self(
            $parent->correlationId ?? $id,
            $id,
            CauseType::Command,
            $command::class,
            null,
            $parent,
            $command,
        );
    }

    /**
     * An event that is processed by a handler. The cause is derived from the stored headers of the event only, so it
     * is the same whether the event is processed in the process that recorded it or in a worker later.
     * An event without a correlation is the root of a flow, its id is the correlation id then.
     *
     * @param string $handler who processes the event, e.g. the id of the subscriber
     */
    public static function event(Message $message, string $handler): self
    {
        $id = $message->header(EventIdHeader::class)->eventId;

        return new self(
            $message->hasHeader(CorrelationHeader::class) ? $message->header(CorrelationHeader::class)->id : $id,
            $id,
            CauseType::Event,
            null,
            $handler,
        );
    }

    /** The cause that was transported over a boundary, e.g. in a queue. */
    public static function fromHeaders(CorrelationHeader $correlation, CausationHeader $causation): self
    {
        return new self(
            $correlation->id,
            $causation->id,
            $causation->type,
            $causation->name,
            $causation->handler,
            $causation->parent ? self::fromHeaders($correlation, $causation->parent) : null,
        );
    }

    /** Whether this is the cause of exactly this command object, then the command is dispatched right now. */
    public function isFor(object $command): bool
    {
        return $this->subject === $command;
    }

    public function correlationHeader(): CorrelationHeader
    {
        return new CorrelationHeader($this->correlationId);
    }

    public function causationHeader(): CausationHeader
    {
        return new CausationHeader(
            $this->id,
            $this->type,
            $this->name,
            $this->handler,
            $this->parent?->causationHeader(),
        );
    }
}
