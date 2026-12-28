<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use PHPWorkerGuard\TestSupport\DockerServer;
use PHPWorkerGuard\TestSupport\Response;

/**
 * One worker thread, so consecutive requests always reach the same worker.
 */
final class SingleWorkerTest extends TestCase
{
    private static ?DockerServer $server = null;

    public static function setUpBeforeClass(): void
    {
        if (!DockerServer::isAvailable()) {
            self::markTestSkipped('Docker is not available.');
        }

        self::$server = self::start(1);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    public function testWorkerPersistsAndStateIsClearedBetweenRequests(): void
    {
        $first = self::get(['user' => 'alice']);
        $second = self::get();

        self::assertSame('alice', $first->value('user'));
        self::assertNull($second->value('user'));
        self::assertSame($first->string('worker'), $second->string('worker'));
        self::assertSame($first->int('request') + 1, $second->int('request'));
        self::assertSame($first->int('request'), $second->int('previous.request_number'));
        self::assertSame('state', $second->string('previous.resetters.executed.0.name'));
        self::assertSame([], $second->value('previous.guard_failures'));
    }

    public function testExceptionIsReportedAndTheWorkerSurvives(): void
    {
        $before = self::get();
        $failed = self::get(['user' => 'alice', 'end' => 'throw']);
        $next = self::get();

        // FrankenPHP reports the exception itself, exactly as it does without the guard.
        self::assertStringContainsString('Uncaught RuntimeException: application failed', $failed->body);
        self::assertSame($before->string('worker'), $next->string('worker'));
        self::assertSame($before->int('request') + 2, $next->int('request'));
        self::assertSame('RuntimeException', $next->string('previous.application_exception'));
        self::assertNull($next->value('user'));
    }

    public function testExitReplacesTheWorkerSoNoStateSurvives(): void
    {
        $exited = self::get(['user' => 'alice', 'hold' => 64, 'end' => 'exit']);
        $next = self::get();

        self::assertSame(200, $exited->status);
        self::assertNotSame($exited->string('worker'), $next->string('worker'));
        self::assertSame(1, $next->int('request'));
        self::assertNull($next->value('user'));
        self::assertSame(0, $next->int('held'));
    }

    public function testLeavingTheLoopAfterFailedCleanupReplacesTheWorker(): void
    {
        $failed = self::get(['reset' => 'fail']);
        $next = self::get();

        self::assertNotSame($failed->string('worker'), $next->string('worker'));
        self::assertSame(1, $next->int('request'));
    }

    public function testCleanupDoesNotDelayTheResponse(): void
    {
        $response = self::get(['reset' => 'slow']);
        $next = self::get();

        self::assertLessThan(0.5, $response->seconds);
        self::assertGreaterThan(600_000_000, $next->int('previous.resetters.executed.0.duration_ns'));
    }

    public function testDetectsARealLeak(): void
    {
        self::get(['end' => 'exit']);

        for ($request = 1; $request <= 12; $request++) {
            self::get(['hold' => 256]);
        }

        $response = self::get();

        self::assertSame('warning', $response->string('previous.severity'));
        self::assertContains('sustained_growth', (array) $response->value('previous.analysis.patterns'));
    }

    /**
     * @param array<string, string|int> $query
     */
    private static function get(array $query = []): Response
    {
        self::assertNotNull(self::$server);

        return self::$server->get($query);
    }

    private static function start(int $workers): DockerServer
    {
        $fixtures = '/repo/packages/frankenphp/tests/Fixtures';

        return DockerServer::start('/worker.php', [
            'SERVER_NAME' => ':80',
            'SERVER_ROOT' => $fixtures,
            'FRANKENPHP_CONFIG' => "worker $fixtures/worker.php $workers",
        ]);
    }
}
