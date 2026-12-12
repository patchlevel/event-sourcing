<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\CausationPropagator;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\CauseType;
use Patchlevel\EventSourcing\Causation\Header\CausationHeader;
use Patchlevel\EventSourcing\Causation\Header\CorrelationHeader;
use Patchlevel\EventSourcing\Store\Header\EventIdHeader;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\CreateProfile;
use Patchlevel\EventSourcing\Tests\Unit\Fixture\ProfileId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CausationPropagator::class)]
final class CausationPropagatorTest extends TestCase
{
    public function testInjectsNothingWithoutACause(): void
    {
        $propagator = new CausationPropagator(new CausationContext());

        self::assertSame([], $propagator->inject());
    }

    public function testInjectsTheCurrentCause(): void
    {
        $context = new CausationContext();
        $propagator = new CausationPropagator($context);

        $context->enter(Cause::command(
            new CreateProfile(ProfileId::fromString('1'), 'name'),
            'c1',
            Cause::external('k', 'request'),
        ));

        self::assertEquals(
            [
                new CorrelationHeader('k'),
                new CausationHeader(
                    'c1',
                    CauseType::Command,
                    CreateProfile::class,
                    null,
                    new CausationHeader('k', CauseType::External, 'request'),
                ),
            ],
            $propagator->inject(),
        );
    }

    public function testExtractEntersTheTransportedCause(): void
    {
        $context = new CausationContext();
        $propagator = new CausationPropagator($context);

        $headers = [
            new EventIdHeader('e1'),
            new CausationHeader('c1', CauseType::Command, CreateProfile::class),
            new CorrelationHeader('k'),
        ];

        $scope = $propagator->extract($headers);

        self::assertSame('k', $context->current()?->correlationId);
        self::assertSame('c1', $context->current()->id);
        self::assertEquals(
            [new CorrelationHeader('k'), new CausationHeader('c1', CauseType::Command, CreateProfile::class)],
            $propagator->inject(),
        );

        $scope->close();

        self::assertNull($context->current());
    }

    public function testExtractNeedsTheCausation(): void
    {
        $context = new CausationContext();
        $propagator = new CausationPropagator($context);

        $scope = $propagator->extract([new CorrelationHeader('k')]);

        self::assertNull($context->current());

        $scope->close();
    }

    public function testExtractNeedsTheCorrelation(): void
    {
        $context = new CausationContext();
        $propagator = new CausationPropagator($context);

        $scope = $propagator->extract([new CausationHeader('c1', CauseType::Command, CreateProfile::class)]);

        self::assertNull($context->current());

        $scope->close();
    }
}
