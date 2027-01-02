<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Unit\Store;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Patchlevel\EventSourcing\Store\Dbal\PostgreSQLPlatformMiddleware;
use Patchlevel\EventSourcing\Store\GinIndexNotSupported;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function sprintf;

#[CoversClass(GinIndexNotSupported::class)]
final class GinIndexNotSupportedTest extends TestCase
{
    public function testCreate(): void
    {
        $exception = new GinIndexNotSupported('payload_index', SQLitePlatform::class);

        self::assertSame(
            sprintf(
                'The store option "payload_index" needs a GIN index, which is not supported on platform %s. Use PostgreSQL and register the %s.',
                SQLitePlatform::class,
                PostgreSQLPlatformMiddleware::class,
            ),
            $exception->getMessage(),
        );
        self::assertSame(0, $exception->getCode());
    }
}
