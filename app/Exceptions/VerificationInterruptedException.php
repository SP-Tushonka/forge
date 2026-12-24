<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a verification could not finish because of a temporary problem, such as a timeout or a Docker failure. The
 * run is retried instead of being recorded as failed.
 */
final class VerificationInterruptedException extends RuntimeException {}
