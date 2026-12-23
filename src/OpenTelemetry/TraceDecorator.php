<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Propagation\ArrayAccessGetterSetter;
use Patchlevel\EventSourcing\Message\Decorator\MessageDecorator;
use Patchlevel\EventSourcing\Message\Message;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;

/** Adds the active trace to a message. Without an active span, e.g. without an sdk, nothing is added. */
final class TraceDecorator implements MessageDecorator
{
    public function __invoke(Message $message): Message
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);

        $getter = ArrayAccessGetterSetter::getInstance();
        $traceparent = $getter->get($carrier, TraceContextPropagator::TRACEPARENT);

        if ($traceparent === null) {
            return $message;
        }

        return $message->withHeader(
            new TraceHeader($traceparent, $getter->get($carrier, TraceContextPropagator::TRACESTATE)),
        );
    }
}
