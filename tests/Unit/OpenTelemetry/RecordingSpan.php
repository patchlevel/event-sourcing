<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\OpenTelemetry;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use Throwable;

final class RecordingSpan extends Span
{
    public string|null $status = null;
    public string|null $statusDescription = null;

    /** @var list<Throwable> */
    public array $exceptions = [];

    /** @var list<string> */
    public array $events = [];

    public bool $ended = false;

    /**
     * @param list<SpanContextInterface> $links
     * @param array<string, mixed>       $attributes
     */
    public function __construct(
        private readonly SpanContextInterface $context,
        public string $name,
        public readonly int $kind,
        public readonly SpanContextInterface|null $parent,
        public array $links,
        public array $attributes,
    ) {
    }

    public function getContext(): SpanContextInterface
    {
        return $this->context;
    }

    public function isRecording(): bool
    {
        return !$this->ended;
    }

    /** @param bool|int|float|string|array<mixed>|null $value */
    public function setAttribute(string $key, bool|int|float|string|array|null $value): SpanInterface
    {
        $this->attributes[$key] = $value;

        return $this;
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function setAttributes(iterable $attributes): SpanInterface
    {
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        return $this;
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function addLink(SpanContextInterface $context, iterable $attributes = []): SpanInterface
    {
        $this->links[] = $context;

        return $this;
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function addEvent(string $name, iterable $attributes = [], int|null $timestamp = null): SpanInterface
    {
        $this->events[] = $name;

        return $this;
    }

    /** @param iterable<non-empty-string, mixed> $attributes */
    public function recordException(Throwable $exception, iterable $attributes = []): SpanInterface
    {
        $this->exceptions[] = $exception;

        return $this;
    }

    public function updateName(string $name): SpanInterface
    {
        $this->name = $name;

        return $this;
    }

    public function setStatus(string $code, string|null $description = null): SpanInterface
    {
        $this->status = $code;
        $this->statusDescription = $description;

        return $this;
    }

    public function end(int|null $endEpochNanos = null): void
    {
        $this->ended = true;
    }
}
