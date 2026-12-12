<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Message\Decorator;

use Patchlevel\EventSourcing\Message\Message;

interface MessageDecorator
{
    public function __invoke(Message $message): Message;
}
