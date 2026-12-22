<?php

declare(strict_types=1);

namespace Demo\Tests\Infrastructure;

use Demo\Infrastructure\Http\ServiceUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slimfony\Core\Exception\ConfigurationException;

final class ServiceUrlTest extends TestCase
{
    public function testRequestAddressesAreBuiltAndEncodedByTheParser(): void
    {
        $prometheus = new ServiceUrl('PROMETHEUS_URL', 'http://prometheus:9090/');

        self::assertSame('http://prometheus:9090/-/ready', $prometheus->to('/-/ready'));
        self::assertSame(
            'http://prometheus:9090/api/v1/query?query=sum%28rate%28x%7Ba%3D%22b%22%7D%5B10s%5D%29%29%20or%20vector%280%29',
            $prometheus->to('/api/v1/query', ['query' => 'sum(rate(x{a="b"}[10s])) or vector(0)']),
        );
        self::assertSame('http://web:8080/.well-known/mercure', new ServiceUrl('MERCURE_URL', 'http://web:8080/.well-known/mercure')->to());
        self::assertSame('https://idp:8443/token?kind=bad_signature', new ServiceUrl('IDP_URL', 'HTTPS://idp:8443')->to('/token', ['kind' => 'bad_signature']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAServiceAddress(): iterable
    {
        yield 'no scheme' => ['web:8080'];
        yield 'not http' => ['ftp://web'];
        yield 'no host' => ['http:///path'];
        yield 'a password in it' => ['http://user:secret@web'];
        yield 'a query' => ['http://web/?x=1'];
        yield 'a fragment' => ['http://web/#x'];
        yield 'not a URL at all' => ['http://exa mple'];
        yield 'empty' => [''];
    }

    #[DataProvider('notAServiceAddress')]
    public function testAnythingButAPlainHttpBaseAddressFailsAtStartUpWithoutRepeatingTheValue(string $url): void
    {
        try {
            new ServiceUrl('API_URL', $url);
            self::fail('accepted: ' . $url);
        } catch (ConfigurationException $e) {
            self::assertStringStartsWith('API_URL must be', $e->getMessage());
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }
}
