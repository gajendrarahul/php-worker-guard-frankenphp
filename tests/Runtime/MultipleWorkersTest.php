<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use PHPWorkerGuard\TestSupport\DockerServer;
use PHPWorkerGuard\TestSupport\Response;

/**
 * Four worker threads inside one process, under concurrent requests.
 */
final class MultipleWorkersTest extends TestCase
{
    private const WORKERS = 4;

    private static ?DockerServer $server = null;

    public static function setUpBeforeClass(): void
    {
        if (!DockerServer::isAvailable()) {
            self::markTestSkipped('Docker is not available.');
        }

        self::$server = self::start(self::WORKERS);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
        self::$server = null;
    }

    public function testThreadsShareAProcessButHaveTheirOwnIdentityAndCounters(): void
    {
        $numbers = [];
        $processes = [];

        foreach (self::concurrently(array_fill(0, 60, ['sleep' => 20])) as $response) {
            $numbers[$response->string('worker')][] = $response->int('request');
            $processes[$response->int('pid')] = true;
        }

        self::assertCount(self::WORKERS, $numbers);
        self::assertCount(1, $processes);

        foreach ($numbers as $served) {
            sort($served);
            self::assertSame(range($served[0], $served[0] + count($served) - 1), $served);
        }
    }

    public function testConcurrentRequestsNeverSeeAnotherUser(): void
    {
        $queries = [];

        for ($i = 0; $i < 120; $i++) {
            $queries[] = $i % 2 === 0 ? ['user' => "user-$i", 'sleep' => 5] : ['sleep' => 5];
        }

        foreach (self::concurrently($queries) as $i => $response) {
            self::assertSame($i % 2 === 0 ? "user-$i" : null, $response->value('user'));
        }
    }

    public function testMemoryOfOneThreadIsNotAttributedToOthers(): void
    {
        $holding = self::concurrently([['hold' => 32 * 1024]])[0]->string('worker');
        $seen = [];

        foreach (self::concurrently(array_fill(0, 60, ['sleep' => 20])) as $response) {
            $worker = $response->string('worker');
            $seen[$worker] = true;

            if ($worker === $holding) {
                self::assertGreaterThan(32 * 1024 * 1024, $response->int('used'));
            } else {
                self::assertLessThan(16 * 1024 * 1024, $response->int('used'));
            }
        }

        self::assertCount(self::WORKERS, $seen);
    }

    /**
     * @param list<array<string, string|int>> $queries
     *
     * @return list<Response>
     */
    private static function concurrently(array $queries): array
    {
        self::assertNotNull(self::$server);

        return self::$server->getConcurrently($queries);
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
