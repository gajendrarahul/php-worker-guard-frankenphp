<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP\Exceptions;

use PHPWorkerGuard\Exceptions\WorkerGuardException;
use RuntimeException;

/**
 * The script does not run under FrankenPHP.
 */
final class FrankenPhpUnavailable extends RuntimeException implements WorkerGuardException
{
    /**
     * Creates the exception.
     */
    public static function create(): self
    {
        return new self('frankenphp_handle_request() does not exist. Run this script as a FrankenPHP worker.');
    }
}
