<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP\Tests\Unit;

use Closure;
use PHPUnit\Framework\TestCase;
use PHPWorkerGuard\Contracts\StateResetter;
use PHPWorkerGuard\DTO\LifecycleState;
use PHPWorkerGuard\DTO\ResetContext;
use PHPWorkerGuard\FrankenPHP\Exceptions\FrankenPhpUnavailable;
use PHPWorkerGuard\FrankenPHP\FrankenPhpWorker;
use PHPWorkerGuard\WorkerGuard;
use RuntimeException;

/**
 * Covers the adapter's own logic with a stand-in for FrankenPHP. Compatibility is proven in the Runtime suite.
 */
final class FrankenPhpWorkerTest extends TestCase
{
    public function testRefusesToStartOutsideFrankenPhp(): void
    {
        $this->expectException(FrankenPhpUnavailable::class);

        new FrankenPhpWorker(WorkerGuard::create());
    }

    public function testCleansUpAfterFrankenPhpFinishedTheResponse(): void
    {
        $order = [];
        $guard = WorkerGuard::create();
        $guard->resetters()->register('state', self::resetter(static function () use (&$order): void {
            $order[] = 'reset';
        }));
        $worker = new FrankenPhpWorker($guard, static function (callable $callback) use (&$order): bool {
            $callback();
            $order[] = 'response finished';

            return true;
        });

        $result = $worker->handleRequest(static function () use (&$order, $guard): void {
            $order[] = $guard->lifecycle()->state()->value;
        });

        self::assertTrue($result);
        self::assertSame(['request_active', 'response finished', 'reset'], $order);
        self::assertSame(1, $worker->lastReport()?->requestNumber);
    }

    public function testStoppingWithoutARequestRunsNoCleanup(): void
    {
        $guard = WorkerGuard::create();
        $guard->resetters()->register('state', self::resetter(static fn () => self::fail('Must not run.')));
        $worker = new FrankenPhpWorker($guard, static fn (callable $callback): bool => false);

        self::assertFalse($worker->handleRequest(static fn () => null));
        self::assertNull($worker->lastReport());
        self::assertSame(0, $guard->context()->requestCount());
    }

    public function testExceptionReachesFrankenPhpUnchanged(): void
    {
        $failure = new RuntimeException('application');
        $seen = null;
        $worker = new FrankenPhpWorker(
            WorkerGuard::create(),
            static function (callable $callback) use (&$seen): bool {
                try {
                    $callback();
                } catch (RuntimeException $seen) {
                }

                return true;
            },
        );

        self::assertTrue($worker->handleRequest(static fn () => throw $failure));
        self::assertSame($failure, $seen);
        self::assertSame(RuntimeException::class, $worker->lastReport()?->applicationExceptionClass);
    }

    public function testCleansUpWhenFrankenPhpItselfThrows(): void
    {
        $guard = WorkerGuard::create();
        $worker = new FrankenPhpWorker($guard, static function (callable $callback): bool {
            $callback();

            throw new RuntimeException('native');
        });

        try {
            $worker->handleRequest(static fn () => null);
            self::fail('The exception must not be hidden.');
        } catch (RuntimeException $exception) {
            self::assertSame('native', $exception->getMessage());
        }

        self::assertSame(LifecycleState::Idle, $guard->lifecycle()->state());
    }

    public function testPassesArgumentsAndResultThrough(): void
    {
        $result = null;
        $worker = new FrankenPhpWorker(
            WorkerGuard::create(),
            static function (callable $callback) use (&$result): bool {
                $result = $callback(2, 3);

                return true;
            },
        );

        $worker->handleRequest(static fn (int $a, int $b): int => $a * $b);

        self::assertSame(6, $result);
    }

    /**
     * @param Closure(): void $reset
     */
    private static function resetter(Closure $reset): StateResetter
    {
        return new class ($reset) implements StateResetter {
            /**
             * @param Closure(): void $reset
             */
            public function __construct(private readonly Closure $reset)
            {
            }

            public function reset(ResetContext $context): void
            {
                ($this->reset)();
            }
        };
    }
}
