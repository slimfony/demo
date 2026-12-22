<?php

declare(strict_types=1);

namespace Demo\Tests\Api\Controller;

use Demo\Api\Controller\DemoRotateController;
use Demo\Api\Controller\DemoTokenController;
use Demo\Imports\RateLimiter;
use Demo\Infrastructure\Http\ServiceUrl;
use Demo\Infrastructure\Idp\HttpTokenSource;
use Demo\Tests\Support\ArrayWindowCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** The free tokens and the key rotation are for the page's buttons, not for a loop: each client gets so many a minute. */
final class DemoControllersTest extends TestCase
{
    private function source(): HttpTokenSource
    {
        return new HttpTokenSource(new ServiceUrl('IDP_URL', 'https://idp.test'), static fn(string $url): string => str_contains($url, '/rotate') ? '{"kid":"k1"}' : '{"token":"a.b.c"}');
    }

    public function testAClientGetsSoManyTokensAMinuteAndEachClientItsOwn(): void
    {
        $controller = new DemoTokenController($this->source(), new RateLimiter(new ArrayWindowCounter(), 2, name: 'token'));
        $from = static fn(string $ip): Request => Request::create('/api/demo-token?kind=valid', 'POST', server: ['REMOTE_ADDR' => $ip]);

        self::assertSame(200, $controller($from('10.0.0.1'))->getStatusCode());
        self::assertSame(200, $controller($from('10.0.0.1'))->getStatusCode());
        $limited = $controller($from('10.0.0.1'));
        self::assertSame(429, $limited->getStatusCode());
        self::assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        self::assertSame(200, $controller($from('10.0.0.2'))->getStatusCode());
    }

    public function testTheKeyCanBeRotatedSoOftenAMinute(): void
    {
        $controller = new DemoRotateController($this->source(), new RateLimiter(new ArrayWindowCounter(), 1, name: 'rotate'));
        $request = static fn(): Request => Request::create('/api/demo-rotate', 'POST');

        self::assertSame(200, $controller($request())->getStatusCode());
        self::assertSame(429, $controller($request())->getStatusCode());
    }
}
