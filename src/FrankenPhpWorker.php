<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP;

use Closure;
use PHPWorkerGuard\DTO\RequestMemoryReport;
use PHPWorkerGuard\FrankenPHP\Exceptions\FrankenPhpUnavailable;
use PHPWorkerGuard\WorkerGuard;
use Throwable;

/**
 * Runs the guard around each request of one FrankenPHP worker. The worker script keeps its own loop.
 *
 * Create it, and its guard, in the worker script before the loop. FrankenPHP runs that script once
 * per worker thread, so every thread gets its own guard.
 */
final class FrankenPhpWorker
{
    /** @var Closure(callable): bool */
    private readonly Closure $handleRequest;

    private ?RequestMemoryReport $lastReport = null;

    /**
     * @param (Closure(callable): bool)|null $handleRequest Replaces frankenphp_handle_request(). Only for tests.
     *
     * @throws FrankenPhpUnavailable When the script does not run under FrankenPHP.
     */
    public function __construct(private readonly WorkerGuard $guard, ?Closure $handleRequest = null)
    {
        if ($handleRequest === null && !function_exists('frankenphp_handle_request')) {
            throw FrankenPhpUnavailable::create();
        }

        $this->handleRequest = $handleRequest ?? frankenphp_handle_request(...);
    }

    /**
     * Waits for a request and handles it. Use it in place of frankenphp_handle_request().
     *
     * Measuring starts when the request arrives. Cleanup runs after FrankenPHP has finished the
     * response, so it does not delay the client. An exception from the handler reaches FrankenPHP
     * unchanged.
     *
     * @return bool False when the worker must stop, as returned by FrankenPHP.
     */
    public function handleRequest(callable $handler): bool
    {
        $lifecycle = $this->guard->lifecycle();
        $started = false;
        $exception = null;
        $this->lastReport = null;

        try {
            return ($this->handleRequest)(
                static function (mixed ...$arguments) use ($handler, $lifecycle, &$started, &$exception): mixed {
                    $lifecycle->beginRequest();
                    $started = true;

                    try {
                        return $handler(...$arguments);
                    } catch (Throwable $failure) {
                        $exception = $failure;

                        throw $failure;
                    }
                },
            );
        } finally {
            // FrankenPHP also returns without a request, when the worker is asked to stop.
            if ($started) {
                $this->lastReport = $lifecycle->endRequest($exception);
            }
        }
    }

    /**
     * Returns the report of the request that the last handleRequest() call served, or null if it served none.
     */
    public function lastReport(): ?RequestMemoryReport
    {
        return $this->lastReport;
    }
}
