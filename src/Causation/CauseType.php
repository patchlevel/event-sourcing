<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Causation;

enum CauseType: string
{
    /** A command, it is not persisted itself. */
    case Command = 'command';

    /** A persisted event that is processed by a subscriber or a listener. */
    case Event = 'event';

    /** A trigger from outside, e.g. a request or a console command. It is the root of a flow. */
    case External = 'external';
}
