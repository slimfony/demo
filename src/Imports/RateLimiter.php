<?php

declare(strict_types=1);

namespace Demo\Imports;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Lets a client through `$limit` times in each fixed window and says how long to wait after that. Each route kind has its
 * own limiter, and so its own budget: the name is part of the counter's key.
 * An IPv6 client is counted by its /64 network: that is what one customer gets, with as many addresses in it as they like.
 * A fixed window lets a client send up to twice the limit around the edge of two windows: good enough to stop a flood,
 * which is all the demo needs.
 */
final class RateLimiter
{
    /**
     * @param \Closure(): int $now seconds since the epoch
     */
    public function __construct(
        private readonly WindowCounter $counter,
        private int $limit { set => $value >= 1 ? $value : throw new \InvalidArgumentException('The limit must be positive.'); },
        private int $windowSeconds = 60 { set => $value >= 1 ? $value : throw new \InvalidArgumentException('The window must be positive.'); },
        private readonly \Closure $now = time(...),
        private readonly string $name = 'sandbox',
    ) {}

    /**
     * @return int|null null when the client may go on, else the seconds until the next window starts
     */
    #[\NoDiscard]
    public function retryAfter(string $client): ?int
    {
        $client = str_contains($client, ':') ? IpUtils::anonymize($client, 0, 8) : $client;
        $now = ($this->now)();
        $window = intdiv($now, $this->windowSeconds);
        if ($this->counter->increment(\sprintf('demo.rate.%s.%s.%d', $this->name, $client, $window), $this->windowSeconds) <= $this->limit) {
            return null;
        }

        return ($window + 1) * $this->windowSeconds - $now;
    }
}
