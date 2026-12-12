<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Causation;

use Patchlevel\EventSourcing\Causation\CausationContext;
use Patchlevel\EventSourcing\Causation\Cause;
use Patchlevel\EventSourcing\Causation\ScopeNotClosedInOrder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(CausationContext::class)]
#[CoversClass(ScopeNotClosedInOrder::class)]
final class CausationContextTest extends TestCase
{
    public function testThereIsNoCauseByDefault(): void
    {
        self::assertNull((new CausationContext())->current());
    }

    public function testRunOpensTheCauseForTheCallback(): void
    {
        $context = new CausationContext();
        $cause = Cause::external('k', 'request');

        $result = $context->run($cause, static fn (): Cause|null => $context->current());

        self::assertSame($cause, $result);
        self::assertNull($context->current());
    }

    public function testRunCanBeNested(): void
    {
        $context = new CausationContext();
        $outer = Cause::external('outer', 'request');
        $inner = Cause::external('inner', 'request');

        $result = $context->run($outer, static function () use ($context, $inner): array {
            $current = $context->run($inner, static fn (): Cause|null => $context->current());

            return [$current, $context->current()];
        });

        self::assertSame([$inner, $outer], $result);
        self::assertNull($context->current());
    }

    public function testRunClosesTheCauseIfTheCallbackThrows(): void
    {
        $context = new CausationContext();
        $outer = Cause::external('outer', 'request');
        $inner = Cause::external('inner', 'request');
        $error = new RuntimeException('error');

        $scope = $context->enter($outer);

        try {
            $context->run($inner, static function () use ($context, $inner, $error): void {
                if ($context->current() === $inner) {
                    throw $error;
                }
            });
            self::fail('exception expected');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertSame($outer, $context->current());

        $scope->close();
    }

    public function testRunClosesTheScopesThatWereLeftOpenInTheCallback(): void
    {
        $context = new CausationContext();
        $outer = Cause::external('outer', 'request');

        $scope = $context->enter($outer);
        $context->run(Cause::external('run', 'request'), static function () use ($context): void {
            $context->enter(Cause::external('left open', 'request'));
        });

        self::assertSame($outer, $context->current());

        $scope->close();

        self::assertNull($context->current());
    }

    public function testEnterOpensTheCauseUntilTheScopeIsClosed(): void
    {
        $context = new CausationContext();
        $outer = Cause::external('outer', 'request');
        $inner = Cause::external('inner', 'request');

        $outerScope = $context->enter($outer);
        self::assertSame($outer, $context->current());

        $innerScope = $context->enter($inner);
        self::assertSame($inner, $context->current());

        $innerScope->close();
        self::assertSame($outer, $context->current());

        $innerScope->close();
        self::assertSame($outer, $context->current());

        $outerScope->close();
        self::assertNull($context->current());
    }

    public function testScopesHaveToBeClosedInReverseOrder(): void
    {
        $context = new CausationContext();
        $inner = Cause::external('inner', 'request');

        $outerScope = $context->enter(Cause::external('outer', 'request'));
        $innerScope = $context->enter($inner);

        try {
            $outerScope->close();
            self::fail('exception expected');
        } catch (ScopeNotClosedInOrder $exception) {
            self::assertSame(
                'The scope of the cause "outer" (external) is closed, but a cause that was entered after it is still open.',
                $exception->getMessage(),
            );
        }

        self::assertSame($inner, $context->current());

        $innerScope->close();
        $outerScope->close();

        self::assertNull($context->current());
    }

    public function testResetClosesAllCauses(): void
    {
        $context = new CausationContext();
        $context->enter(Cause::external('outer', 'request'));
        $context->enter(Cause::external('inner', 'request'));

        $context->reset();

        self::assertNull($context->current());
    }

    public function testClosingAScopeAfterAResetDoesNothing(): void
    {
        $context = new CausationContext();
        $first = $context->enter(Cause::external('first', 'request'));
        $second = $context->enter(Cause::external('second', 'request'));

        $context->reset();

        $next = Cause::external('next', 'request');
        $context->enter($next);

        $second->close();
        $first->close();

        self::assertSame($next, $context->current());
    }
}
