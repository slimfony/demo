<?php

declare(strict_types=1);

namespace Demo\Tests\Api\Controller;

use Demo\Api\Controller\StatsController;
use Demo\Infrastructure\SharedCache;
use Demo\Tests\Support\FakePrometheus;
use Demo\Tests\Support\RequiresApcu;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StatsControllerTest extends TestCase
{
    use RequiresApcu;

    protected function setUp(): void
    {
        $this->requireApcu();
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->forget();
    }

    private function forget(): void
    {
        apcu_delete('demo.stats');
        apcu_delete('demo.stats.lock');
    }

    public function testNumbersComeFromPrometheusInTheUnitsThePageShowsAndAreSharedForASecond(): void
    {
        $prometheus = new FakePrometheus([
            'sum(rate(http_requests_total[10s]))' => 8421.5,
            'histogram_quantile(0.99, sum by (le) (rate(http_request_duration_seconds_bucket[10s])))' => 0.0000234,
            'sum(http_requests_total)' => 120000.0,
            'sum(php_gc_runs_total) or vector(0)' => 42.0,
            'sum(rate(php_gc_collected_total[10s])) or vector(0)' => 310.5,
            'max(php_memory_bytes)' => 33554432.0,
            'sum(frankenphp_busy_workers)' => 5.0,
            'sum(frankenphp_total_workers)' => 16.0,
        ]);
        $controller = new StatsController($prometheus, new SharedCache());

        $first = json_decode((string) $controller(Request::create('/api/stats'))->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        $controller(Request::create('/api/stats'));

        self::assertIsArray($first);
        self::assertSame(8421.5, $first['requests_per_second']);
        self::assertSame(23.4, $first['p99_microseconds'], 'seconds are shown as microseconds');
        self::assertEqualsWithDelta(120000, $first['requests_total'], 0.0); // JSON has one number type
        self::assertEqualsWithDelta(42, $first['gc_runs_total'], 0.0);
        self::assertSame(310.5, $first['gc_cycles_per_second']);
        self::assertEqualsWithDelta(33554432, $first['memory_bytes'], 0.0);
        self::assertEqualsWithDelta(5, $first['busy_workers'], 0.0);
        self::assertEqualsWithDelta(16, $first['total_workers'], 0.0);
        self::assertSame(8, $prometheus->queries, 'the second call is served from the one-second share, Prometheus is not asked again');
    }

    public function testNoDataYetIsNullNotAnError(): void
    {
        $body = json_decode((string) new StatsController(new FakePrometheus([]), new SharedCache())(Request::create('/api/stats'))->getContent(), true, 8, \JSON_THROW_ON_ERROR);

        self::assertIsArray($body);
        self::assertNull($body['requests_per_second']);
        self::assertNull($body['p99_microseconds']);
        self::assertNull($body['busy_workers']);
    }

    public function testWhileOneRequestAsksPrometheusAgainTheOthersAreServedTheOldNumbers(): void
    {
        $clock = 1000.0;
        $prometheus = new FakePrometheus(['sum(http_requests_total)' => 7.0]);
        $controller = new StatsController($prometheus, new SharedCache(static function () use (&$clock): float {
            return $clock;
        }));
        $controller(Request::create('/api/stats'));
        $asked = $prometheus->queries;

        $clock += 10; // expired
        apcu_add('demo.stats.lock', 1, 5); // and another request is already asking
        $controller(Request::create('/api/stats'));

        self::assertSame($asked, $prometheus->queries, 'Prometheus is asked by the one request that holds the lock, not by this one');
    }
}
