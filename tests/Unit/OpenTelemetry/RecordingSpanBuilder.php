<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;

use function count;
use function sprintf;

final class RecordingSpanBuilder implements SpanBuilderInterface
{
    private ContextInterface|false|null $parent = null;

    /** @var list<SpanContextInterface> */
    private array $links = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    private int $kind = SpanKind::KIND_INTERNAL;

    public function __construct(
        private readonly RecordingTracerProvider $provider,
        private readonly string $name,
    ) {
    }

    public function setParent(ContextInterface|false|null $context): SpanBuilderInterface
    {
        $this->parent = $context;

        return $this;
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanBuilderInterface
    {
        $this->links[] = $context;

        return $this;
    }

    public function setAttribute(string $key, mixed $value): SpanBuilderInterface
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function setAttributes(iterable $attributes): SpanBuilderInterface
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        return $this;
    }

    public function setStartTimestamp(int $timestampNanos): SpanBuilderInterface
    {
        return $this;
    }

    public function setSpanKind(int $spanKind): SpanBuilderInterface
    {
        $this->kind = $spanKind;

        return $this;
    }

    public function startSpan(): SpanInterface
    {
        $number = count($this->provider->spans) + 1;
        $parent = null;

        if ($this->parent !== false) {
            $parentContext = Span::fromContext($this->parent ?? Context::getCurrent())->getContext();

            if ($parentContext->isValid()) {
                $parent = $parentContext;
            }
        }

        $span = new RecordingSpan(
            SpanContext::create(
                $parent?->getTraceId() ?? sprintf('%032x', $number),
                sprintf('%016x', $number),
                $parent?->getTraceFlags() ?? 1,
            ),
            $this->name,
            $this->kind,
            $parent,
            $this->links,
            $this->attributes,
        );

        $this->provider->spans[] = $span;

        return $span;
    }
}
