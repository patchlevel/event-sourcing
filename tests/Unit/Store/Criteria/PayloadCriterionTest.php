<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Store\Criteria;

use Patchlevel\EventSourcing\Store\Criteria\PayloadCriterion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PayloadCriterion::class)]
final class PayloadCriterionTest extends TestCase
{
    public function testInstantiate(): void
    {
        $object = new PayloadCriterion(['name' => 'test']);

        self::assertSame(['name' => 'test'], $object->payload);
    }
}
