<?php

declare(strict_types=1);

namespace App\Enums;

enum PushResult
{
    case Delivered;
    // The browser unsubscribed or the app was removed; this address will never work again.
    case Expired;
    // The push service was busy or unreachable.
    case Retry;
    // Refused for a reason that trying again won't change, such as the wrong VAPID keys.
    case Rejected;
}
