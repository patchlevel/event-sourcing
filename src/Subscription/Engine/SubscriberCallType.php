<?php

declare(strict_types=1);

namespace Patchlevel\EventSourcing\Subscription\Engine;

enum SubscriberCallType: string
{
    /** The subscribe methods of the subscriber are called with the message. */
    case Subscribe = 'subscribe';

    /** The failed method of the subscriber is called with the message the subscription finally failed on. */
    case Failed = 'failed';
}
