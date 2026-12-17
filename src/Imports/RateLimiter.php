<?php

declare(strict_types=1);

namespace Demo\Imports;

/**
 * Lets a client through `$limit` times in each fixed window and says how long to wait after that. Each route kind has its
 * own limiter, and so its own budget: the name is part of the counter's key.
 * A fixed window lets a client send up to twice the limit around the edge of two windows: good enough to stop a flood,
 * which is all the demo needs.
 */
final class RateLimiter
{
    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): int)|null $now seconds; defaults to time()
     */
    public function __construct(
        private readonly WindowCounter $counter,
        private int $limit { set => $value >= 1 ? $value : throw new \InvalidArgumentException('The limit must be positive.'); },
        private int $windowSeconds = 60 { set => $value >= 1 ? $value : throw new \InvalidArgumentException('The window must be positive.'); },
        ?\Closure $now = null,
        private readonly string $name = 'sandbox',
    ) {
        $this->now = $now ?? time(...);
    }

    /**
     * @return int|null null when the client may go on, else the seconds until the next window starts
     */
    public function retryAfter(string $client): ?int
    {
        $now = ($this->now)();
        $window = intdiv($now, $this->windowSeconds);
        if ($this->counter->increment(\sprintf('demo.rate.%s.%s.%d', $this->name, $client, $window), $this->windowSeconds) <= $this->limit) {
            return null;
        }

        return ($window + 1) * $this->windowSeconds - $now;
    }
}
