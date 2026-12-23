<?php

declare(strict_types=1);

namespace Demo\Tests\Imports;

use Demo\Imports\RateLimiter;
use Demo\Tests\Support\ArrayWindowCounter;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    public function testAClientIsLetThroughUpToTheLimitThenToldHowLongToWait(): void
    {
        $now = 999_999_970; // exactly 10 seconds into a 60 second window
        $limiter = new RateLimiter(new ArrayWindowCounter(), limit: 3, windowSeconds: 60, now: static function () use (&$now): int {
            return $now;
        });

        self::assertNull($limiter->retryAfter('a'));
        self::assertNull($limiter->retryAfter('a'));
        self::assertNull($limiter->retryAfter('a'));
        self::assertSame(50, $limiter->retryAfter('a')); // the next window starts in 50 seconds
        self::assertNull($limiter->retryAfter('b'), 'another client has its own count');

        $now += 60; // a new window
        self::assertNull($limiter->retryAfter('a'));
    }

    public function testEachNamedLimiterHasItsOwnBudgetForTheSameClient(): void
    {
        $counter = new ArrayWindowCounter();
        $tokens = new RateLimiter($counter, 1, name: 'token');
        $uploads = new RateLimiter($counter, 1, name: 'upload');

        self::assertNull($tokens->retryAfter('a'));
        self::assertNotNull($tokens->retryAfter('a'));
        self::assertNull($uploads->retryAfter('a'), 'a flood of tokens does not use up the uploads');
    }

    public function testAnIpv6ClientIsCountedByItsNetworkNotByItsAddress(): void
    {
        $limiter = new RateLimiter(new ArrayWindowCounter(), 1);

        self::assertNull($limiter->retryAfter('2001:db8:1:2::1'));
        self::assertNotNull($limiter->retryAfter('2001:db8:1:2:ffff::9'), 'another address of the same /64');
        self::assertNull($limiter->retryAfter('2001:db8:1:3::1'), 'another network');
        self::assertNull($limiter->retryAfter('203.0.113.1'));
        self::assertNull($limiter->retryAfter('203.0.113.2'), 'IPv4 addresses are counted one by one');
    }

    public function testALimitOrWindowThatCannotWorkIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $limiter = new RateLimiter(new ArrayWindowCounter(), 0);
        (void) $limiter->retryAfter('a'); // not reached
    }
}
