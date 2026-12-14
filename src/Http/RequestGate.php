<?php

declare(strict_types=1);

namespace DomainSolutions\Http;

/**
 * Cross-process concurrency and single-flight gate backed by file locks.
 *
 * PHP-FPM workers are separate processes, so an in-memory semaphore would
 * limit nothing. flock() locks are released automatically when a worker exits
 * or crashes, which makes them a safe fit for bounding external calls (for
 * example RDAP) across the whole pool.
 */
final class RequestGate
{
    public function __construct(private string $directory)
    {
    }

    /**
     * Run the callback while holding one of $limit slots for $key. Waits at
     * most $waitMs milliseconds for a free slot, then throws RequestBusyException.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(string $key, int $limit, int $waitMs, callable $work): mixed
    {
        $limit = max(1, $limit);
        $waitMs = max(0, $waitMs);
        if (!$this->ensureDirectory()) {
            return $work();
        }

        $deadline = microtime(true) + $waitMs / 1000;
        $prefix = $this->prefix($key);
        $start = random_int(0, $limit - 1);

        while (true) {
            for ($offset = 0; $offset < $limit; $offset++) {
                $slot = ($start + $offset) % $limit;
                $handle = @fopen($this->directory . '/' . $prefix . '-' . $slot . '.lock', 'c');
                if ($handle === false) {
                    continue;
                }
                if (@flock($handle, LOCK_EX | LOCK_NB)) {
                    try {
                        return $work();
                    } finally {
                        @flock($handle, LOCK_UN);
                        @fclose($handle);
                    }
                }
                @fclose($handle);
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RequestBusyException('The upstream request queue is busy; retry shortly.', 1);
            }
            usleep((int) max(1_000, min(20_000, $remaining * 1_000_000)));
        }
    }

    /**
     * Run the callback under an exclusive lock for $key. Useful for
     * single-flight deduplication of identical cache misses.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function lock(string $key, int $waitMs, callable $work): mixed
    {
        $waitMs = max(0, $waitMs);
        if (!$this->ensureDirectory()) {
            return $work();
        }

        $handle = @fopen($this->directory . '/' . $this->prefix('lock:' . $key) . '.lock', 'c');
        if ($handle === false) {
            return $work();
        }

        $deadline = microtime(true) + $waitMs / 1000;
        while (!@flock($handle, LOCK_EX | LOCK_NB)) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                @fclose($handle);
                throw new RequestBusyException('An identical upstream request is already in flight; retry shortly.', 1);
            }
            usleep((int) max(1_000, min(20_000, $remaining * 1_000_000)));
        }

        try {
            return $work();
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    private function prefix(string $key): string
    {
        return 'req-' . hash('sha256', $key);
    }

    private function ensureDirectory(): bool
    {
        if (is_dir($this->directory)) {
            return true;
        }
        if (@mkdir($this->directory, 0777, true) || is_dir($this->directory)) {
            return true;
        }
        error_log('[domain-solutions] Could not create request gate directory: ' . $this->directory);

        return false;
    }
}
