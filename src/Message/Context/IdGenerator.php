<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Context;

/** Generates the ids of messages: events and commands. */
interface IdGenerator
{
    public function generate(): string;
}
