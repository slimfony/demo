<?php

declare(strict_types=1);

namespace Demo\Infrastructure;

/**
 * Answers the page polls for are computed once a second, however many visitors ask: the value lives in APCu (shared by every
 * thread of the server process). When it expires exactly one request computes the next one (an `apcu_add` lock) while the others
 * go on serving the old value, so a slow database or Prometheus is asked once, not by every request that arrives meanwhile.
 */
final readonly class SharedCache
{
    private const int KEEP_SECONDS = 60; // how long an expired value stays around to be served while the next one is computed
    private const int LOCK_SECONDS = 5; // a computation that dies leaves its lock for this long at most

    /** @var \Closure(): float */
    private \Closure $now;

    /**
     * @param (\Closure(): float)|null $now seconds since the epoch; defaults to microtime(true)
     */
    public function __construct(?\Closure $now = null)
    {
        $this->now = $now ?? static fn(): float => microtime(true);
    }

    /**
     * @param \Closure(): array<string, mixed> $compute
     *
     * @return array<string, mixed>
     */
    public function remember(string $key, int $seconds, \Closure $compute): array
    {
        $now = ($this->now)();
        $entry = apcu_fetch($key);
        $stale = null;
        if (\is_array($entry) && \is_float($entry['at'] ?? null) && \is_array($entry['value'] ?? null)) {
            /** @var array<string, mixed> $value */
            $value = $entry['value'];
            if ($now - $entry['at'] < $seconds) {
                return $value;
            }
            $stale = $value;
        }

        $lock = $key . '.lock';
        $mine = apcu_add($lock, 1, self::LOCK_SECONDS);
        if (!$mine && null !== $stale) {
            return $stale; // another request is computing the next value
        }

        try {
            $value = $compute();
            apcu_store($key, ['at' => $now, 'value' => $value], self::KEEP_SECONDS);

            return $value;
        } finally {
            if ($mine) {
                apcu_delete($lock);
            }
        }
    }

    /** The next call computes again (after a change the page is waiting to see). */
    public function forget(string $key): void
    {
        apcu_delete($key);
    }
}
