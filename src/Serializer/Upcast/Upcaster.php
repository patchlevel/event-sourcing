<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Serializer\Upcast;

/** @deprecated since 3.24.0 will be removed with 4.0.0, use the UpcastExtension of patchlevel/hydrator instead, or event aliases to rename events */
interface Upcaster
{
    public function __invoke(Upcast $upcast): Upcast;
}
