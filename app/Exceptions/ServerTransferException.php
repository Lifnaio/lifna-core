<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Why a server can't change owner. The message is written for the customer. */
class ServerTransferException extends \RuntimeException {}
