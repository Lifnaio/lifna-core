<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A security update failure that retrying cannot fix, such as failed repository CI.
 */
class PilotNeedsReviewException extends RuntimeException {}
