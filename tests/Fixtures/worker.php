<?php

declare(strict_types=1);

use PHPWorkerGuard\Configuration\WorkerGuardConfig;
use PHPWorkerGuard\Contracts\StateResetter;
use PHPWorkerGuard\DTO\ResetContext;
use PHPWorkerGuard\FrankenPHP\FrankenPhpWorker;
use PHPWorkerGuard\Reporting\ReportFormatter;
use PHPWorkerGuard\WorkerGuard;

require __DIR__ . '/../../../../vendor/autoload.php';

/**
 * A deliberately unsafe application: it lives as long as the worker and keeps data between requests.
 */
$state = new class () implements StateResetter {
    public ?string $user = null;

    public string $nextReset = '';

    /** @var list<string> */
    public array $held = [];

    public function reset(ResetContext $context): void
    {
        $this->user = null;
        $mode = $this->nextReset;
        $this->nextReset = '';

        if ($mode === 'slow') {
            usleep(700_000);
        } elseif ($mode === 'fail') {
            throw new RuntimeException('reset failed');
        }
    }
};

$guard = WorkerGuard::create(new WorkerGuardConfig(sampleSize: 8, growthThresholdBytes: 512 * 1024));
$guard->resetters()->register('state', $state);
$worker = new FrankenPhpWorker($guard);
$previous = null;

$handler = static function () use ($state, $guard, &$previous): void {
    $query = array_map(static fn (mixed $value): string => is_string($value) ? $value : '', $_GET);
    $state->user = $query['user'] ?? $state->user;
    $state->nextReset = $query['reset'] ?? '';

    if (isset($query['hold'])) {
        $state->held[] = str_repeat('x', (int) $query['hold'] * 1024);
    }

    usleep((int) ($query['sleep'] ?? 0) * 1000);
    header('Content-Type: application/json');

    echo json_encode([
        'worker' => $guard->context()->workerId,
        'request' => $guard->context()->requestCount(),
        'pid' => getmypid(),
        'user' => $state->user,
        'held' => array_sum(array_map(strlen(...), $state->held)),
        'used' => memory_get_usage(),
        'previous' => $previous,
    ], JSON_THROW_ON_ERROR);

    match ($query['end'] ?? '') {
        'throw' => throw new RuntimeException('application failed'),
        'exit' => exit(0),
        default => null,
    };
};

while ($worker->handleRequest($handler)) {
    $report = $worker->lastReport();
    $previous = $report === null ? null : (new ReportFormatter())->toArray($report);

    // The documented way to replace a worker whose state could not be cleaned.
    if ($report?->resets->hasFailures() === true) {
        break;
    }
}
