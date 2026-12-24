<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The move was closed by someone else, such as the recovery of a worker thought dead, so this attempt must stop without undoing anything. */
class MoveSupersededException extends RuntimeException {}
