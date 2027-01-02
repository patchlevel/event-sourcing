<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Tests\Integration\Store\Header;

use Patchlevel\EventSourcing\Attribute\Header;

#[Header('flag')]
final class FlagHeader
{
}
