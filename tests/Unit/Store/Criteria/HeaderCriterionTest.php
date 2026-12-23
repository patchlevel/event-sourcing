<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Store\Criteria;

use Patchlevel\EventSourcing\Store\Criteria\HeaderCriterion;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HeaderCriterion::class)]
final class HeaderCriterionTest extends TestCase
{
    public function testInstantiate(): void
    {
        $object = new HeaderCriterion(['trace' => ['traceId' => '1']]);

        self::assertSame(['trace' => ['traceId' => '1']], $object->headers);
    }
}
