<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A release could not be packaged, published or verified. Deploys must stop on it.
 */
class ReleaseArtifactException extends RuntimeException {}
