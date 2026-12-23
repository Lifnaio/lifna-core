<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The push service could not take a notification just now. Thrown so the queue tries again. */
class PushDeliveryFailed extends RuntimeException {}
