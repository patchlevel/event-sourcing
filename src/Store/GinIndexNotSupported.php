<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Store;

use Patchlevel\EventSourcing\Store\Dbal\PostgreSQLPlatformMiddleware;

use function sprintf;

final class GinIndexNotSupported extends StoreException
{
    /** @param class-string $platform */
    public function __construct(string $option, string $platform)
    {
        parent::__construct(
            sprintf(
                'The store option "%s" needs a GIN index, which is not supported on platform %s. Use PostgreSQL and register the %s.',
                $option,
                $platform,
                PostgreSQLPlatformMiddleware::class,
            ),
        );
    }
}
