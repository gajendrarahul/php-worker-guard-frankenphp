<?php

declare(strict_types=1);

namespace PHPWorkerGuard\FrankenPHP\Tests\Runtime;

use PHPUnit\Framework\Assert;

final readonly class Response
{
    public function __construct(
        public int $status,
        public string $body,
        public float $seconds,
    ) {
    }

    /**
     * Returns a value from the JSON body. Dots separate nested keys.
     */
    public function value(string $path): mixed
    {
        $value = json_decode($this->body, true);
        Assert::assertIsArray($value, 'Unexpected response: ' . $this->body);

        foreach (explode('.', $path) as $key) {
            Assert::assertIsArray($value, $path);
            Assert::assertArrayHasKey($key, $value, $path);
            $value = $value[$key];
        }

        return $value;
    }

    public function string(string $path): string
    {
        $value = $this->value($path);
        Assert::assertIsString($value, $path);

        return $value;
    }

    public function int(string $path): int
    {
        $value = $this->value($path);
        Assert::assertIsInt($value, $path);

        return $value;
    }
}
