<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP\Tests\Runtime;

use CurlHandle;
use RuntimeException;

/**
 * A real FrankenPHP server in a Docker container, running the test worker.
 */
final readonly class FrankenPhpServer
{
    private function __construct(private string $container, private string $url)
    {
    }

    public static function start(int $workers): self
    {
        $image = getenv('FRANKENPHP_IMAGE');
        $root = dirname(__DIR__, 4);
        $fixtures = '/repo/packages/frankenphp/tests/Fixtures';
        $container = self::docker(
            'run',
            '--detach',
            '--rm',
            '--publish=127.0.0.1::80',
            "--volume=$root:/repo:ro",
            '--env=SERVER_NAME=:80',
            "--env=SERVER_ROOT=$fixtures",
            "--env=FRANKENPHP_CONFIG=worker $fixtures/worker.php $workers",
            is_string($image) && $image !== '' ? $image : 'dunglas/frankenphp:1-php8.2',
        );
        $server = new self($container, 'http://' . self::docker('port', $container, '80/tcp') . '/worker.php');

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $handle = $server->handle([]);
            curl_exec($handle);

            if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200) {
                return $server;
            }

            usleep(100_000);
        }

        $logs = shell_exec('docker logs ' . escapeshellarg($container) . ' 2>&1');
        $server->stop();

        throw new RuntimeException('FrankenPHP did not start: ' . $logs);
    }

    public static function isAvailable(): bool
    {
        exec('docker info 2>/dev/null', $output, $status);

        return $status === 0;
    }

    public function stop(): void
    {
        self::docker('rm', '--force', $this->container);
    }

    /**
     * @param array<string, string|int> $query
     */
    public function get(array $query = []): Response
    {
        return $this->getConcurrently([$query])[0];
    }

    /**
     * Sends all requests at the same time.
     *
     * @param list<array<string, string|int>> $queries
     *
     * @return list<Response>
     */
    public function getConcurrently(array $queries): array
    {
        $multi = curl_multi_init();
        $handles = array_map($this->handle(...), $queries);

        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }

        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        return array_map(static fn (CurlHandle $handle): Response => new Response(
            curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            (string) curl_multi_getcontent($handle),
            curl_getinfo($handle, CURLINFO_TOTAL_TIME),
        ), $handles);
    }

    /**
     * @param array<string, string|int> $query
     */
    private function handle(array $query): CurlHandle
    {
        $handle = curl_init($this->url . '?' . http_build_query($query));

        if ($handle === false) {
            throw new RuntimeException('Cannot create a request.');
        }

        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);

        return $handle;
    }

    private static function docker(string ...$arguments): string
    {
        exec('docker ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $output, $status);

        if ($status !== 0) {
            throw new RuntimeException('Docker failed: ' . implode("\n", $output));
        }

        return trim($output[0] ?? '');
    }
}
