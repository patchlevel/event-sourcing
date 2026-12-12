<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\OpenTelemetry;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\CommandBus\CommandBus;

use function strrchr;
use function substr;

/**
 * Creates a span for every dispatched command. To get the correlation and the id of the command as attributes, it has
 * to be inside of the causation command bus.
 */
final class TracingCommandBus implements CommandBus
{
    private readonly Instrumentation $instrumentation;

    public function __construct(
        private readonly CommandBus $commandBus,
        TracerProviderInterface|null $tracerProvider = null,
        private readonly CausationContext|null $causationContext = null,
    ) {
        $this->instrumentation = new Instrumentation($tracerProvider);
    }

    public function dispatch(object $command): void
    {
        $tracer = $this->instrumentation->tracer();

        if (!$tracer->isEnabled()) {
            $this->commandBus->dispatch($command);

            return;
        }

        $shortName = strrchr($command::class, '\\');

        $builder = $tracer
            ->spanBuilder('command ' . ($shortName === false ? $command::class : substr($shortName, 1)))
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('patchlevel.command.class', $command::class);

        $cause = $this->causationContext?->current();

        if ($cause?->isFor($command)) {
            $builder
                ->setAttribute('patchlevel.correlation_id', $cause->correlationId)
                ->setAttribute('patchlevel.message.id', $cause->id);
        }

        Instrumentation::run($builder, function () use ($command): void {
            $this->commandBus->dispatch($command);
        });
    }
}
