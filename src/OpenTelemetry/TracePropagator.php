<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\Propagation\ArrayAccessGetterSetter;
use Patchlevel\EventSourcing\Message\Context\ContextPropagator;
use Patchlevel\EventSourcing\Message\Context\Scope;
use Patchlevel\EventSourcing\OpenTelemetry\Header\TraceHeader;

/** Carries the active trace. Without an active span, e.g. without an sdk, nothing is carried. */
final class TracePropagator implements ContextPropagator
{
    /** @return list<object> */
    public function inject(): array
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier);

        $getter = ArrayAccessGetterSetter::getInstance();
        $traceparent = $getter->get($carrier, TraceContextPropagator::TRACEPARENT);

        if ($traceparent === null) {
            return [];
        }

        return [new TraceHeader($traceparent, $getter->get($carrier, TraceContextPropagator::TRACESTATE))];
    }

    /** @param list<object> $headers */
    public function extract(array $headers): Scope
    {
        foreach ($headers as $header) {
            if (!($header instanceof TraceHeader)) {
                continue;
            }

            $scope = self::context($header, Context::getCurrent())->activate();

            return new Scope(static function () use ($scope): void {
                $scope->detach();
            });
        }

        return new Scope();
    }

    /** The given context with the trace of the header as its span, the context itself if the header is invalid. */
    public static function context(TraceHeader $header, ContextInterface $context): ContextInterface
    {
        $carrier = [TraceContextPropagator::TRACEPARENT => $header->traceparent];

        if ($header->tracestate !== null) {
            $carrier[TraceContextPropagator::TRACESTATE] = $header->tracestate;
        }

        return TraceContextPropagator::getInstance()->extract($carrier, null, $context);
    }
}
