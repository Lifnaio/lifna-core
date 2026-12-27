<?php

declare(strict_types=1);

namespace App\Exceptions;

/** An admin stopped a queued job from the Queue page. */
class JobStoppedException extends \RuntimeException {}
