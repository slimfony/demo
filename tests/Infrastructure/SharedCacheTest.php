<?php

declare(strict_types=1);

namespace Demo\Tests\Infrastructure;

use Demo\Infrastructure\SharedCache;
use Demo\Tests\Support\RequiresApcu;
use PHPUnit\Framework\TestCase;

final class SharedCacheTest extends TestCase
{
    use RequiresApcu;

    private const string KEY = 'demo.test.shared-cache';

    private float $clock = 1000.0;
    private int $computed = 0;
    private SharedCache $cache;

    protected function setUp(): void
    {
        $this->requireApcu();
        $this->forget();
        $this->cache = new SharedCache(fn(): float => $this->clock);
    }

    protected function tearDown(): void
    {
        $this->forget();
    }

    private function forget(): void
    {
        apcu_delete(self::KEY);
        apcu_delete(self::KEY . '.lock');
    }

    /** @return array<string, mixed> */
    private function get(): array
    {
        return $this->cache->remember(self::KEY, 1, fn(): array => ['n' => ++$this->computed]);
    }

    public function testTheValueIsComputedOnceAndSharedUntilItExpires(): void
    {
        self::assertSame(['n' => 1], $this->get());
        $this->clock += 0.9;
        self::assertSame(['n' => 1], $this->get(), 'within the second: shared');
        $this->clock += 0.2;
        self::assertSame(['n' => 2], $this->get(), 'after the second: computed again');
        self::assertFalse(apcu_exists(self::KEY . '.lock'), 'the lock is gone once the value is computed');
    }

    public function testWhileOneRequestComputesTheNextValueTheOthersGetTheOldOne(): void
    {
        $this->get();
        $this->clock += 5;
        apcu_add(self::KEY . '.lock', 1, 5); // another request holds the lock: it is computing

        self::assertSame(['n' => 1], $this->get(), 'the expired value is served, not recomputed');
        self::assertSame(1, $this->computed);
        self::assertTrue(apcu_exists(self::KEY . '.lock'), 'the lock is not ours to remove');
    }

    public function testWithNothingToServeEveryRequestComputesEvenWhileAnotherDoes(): void
    {
        apcu_add(self::KEY . '.lock', 1, 5);

        self::assertSame(['n' => 1], $this->get());
        self::assertTrue(apcu_exists(self::KEY . '.lock'));
    }

    public function testAFailedComputationReleasesTheLockAndKeepsTheOldValue(): void
    {
        $this->get();
        $this->clock += 5;

        try {
            (void) $this->cache->remember(self::KEY, 1, static fn(): array => throw new \RuntimeException('the database is away'));
            self::fail('The failure should reach the caller.');
        } catch (\RuntimeException) {
        }

        self::assertFalse(apcu_exists(self::KEY . '.lock'));
        self::assertSame(['n' => 2], $this->get(), 'the next request tries again');
    }

    public function testForgettingMakesTheNextCallCompute(): void
    {
        $this->get();
        $this->cache->forget(self::KEY);

        self::assertSame(['n' => 2], $this->get());
    }
}
