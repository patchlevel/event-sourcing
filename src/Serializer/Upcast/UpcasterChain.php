<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Serializer\Upcast;

/** @deprecated since 3.24.0 will be removed with 4.0.0, use the UpcastExtension of patchlevel/hydrator instead */
final class UpcasterChain implements Upcaster
{
    /** @param iterable<Upcaster> $upcaster */
    public function __construct(
        private readonly iterable $upcaster,
    ) {
    }

    public function __invoke(Upcast $upcast): Upcast
    {
        foreach ($this->upcaster as $upcaster) {
            $upcast = $upcaster($upcast);
        }

        return $upcast;
    }
}
