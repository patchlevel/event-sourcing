<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\DecisionModel;

use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\Serializer\AttributeEventTagExtractor;
use Patchlevel\EventSourcing\Serializer\EventTagExtractor;
use Patchlevel\EventSourcing\Store\AppendCondition;
use Patchlevel\EventSourcing\Store\AppendStore;
use Patchlevel\EventSourcing\Store\Header\StreamNameHeader;
use Patchlevel\EventSourcing\Store\Header\TagsHeader;

use function array_map;

/** @experimental */
final class StoreEventAppender implements EventAppender
{
    public function __construct(
        private readonly AppendStore $store,
        private readonly EventTagExtractor $eventTagExtractor = new AttributeEventTagExtractor(),
        private readonly string $defaultStreamName = 'main',
        private readonly MessageDecorator|null $messageDecorator = null,
    ) {
    }

    /** @param list<object> $events */
    public function append(
        array $events,
        AppendCondition|null $appendCondition = null,
        string|null $streamName = null,
    ): void {
        if ($events === []) {
            return;
        }

        $messageDecorator = $this->messageDecorator;

        $messages = array_map(
            function (object $event) use ($streamName, $messageDecorator): Message {
                $message = Message::create($event)
                    ->withHeader(new StreamNameHeader($streamName ?? $this->defaultStreamName))
                    ->withHeader(new TagsHeader($this->eventTagExtractor->extract($event)));

                if ($messageDecorator) {
                    return $messageDecorator($message);
                }

                return $message;
            },
            $events,
        );

        $this->store->append($messages, $appendCondition);
    }
}
