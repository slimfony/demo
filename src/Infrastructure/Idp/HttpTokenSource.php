<?php

declare(strict_types=1);

namespace Demo\Infrastructure\Idp;

use Demo\Idp\TokenKind;
use Demo\Infrastructure\Http\ServiceUrl;

/**
 * Asks the demo identity provider for a token over HTTPS. The provider's certificate comes from a private CA that
 * PHP trusts through `openssl.cafile`, so the connection is verified like any other.
 */
final readonly class HttpTokenSource
{
    /**
     * @param \Closure(string): string $post returns the response body of a POST to a URL; by default a bounded, verified HTTPS request
     */
    public function __construct(
        private ServiceUrl $idp,
        private \Closure $post = self::request(...),
    ) {}

    #[\NoDiscard]
    public function token(TokenKind $kind): string
    {
        $body = json_decode(($this->post)($this->idp->to('/token', ['kind' => $kind->value])), true, 4);
        $token = \is_array($body) ? ($body['token'] ?? null) : null;

        return \is_string($token) ? $token : throw new \RuntimeException('The identity provider returned no token.');
    }

    /** Asks the provider to sign with a new key; returns the new key id. */
    public function rotate(): string
    {
        $body = json_decode(($this->post)($this->idp->to('/rotate')), true, 4);
        $kid = \is_array($body) ? ($body['kid'] ?? null) : null;

        return \is_string($kid) ? $kid : throw new \RuntimeException('The identity provider returned no key id.');
    }

    private static function request(string $url): string // @phpstan-ignore method.unused (the default of $post)
    {
        $context = stream_context_create([
            'http' => ['method' => 'POST', 'timeout' => 2.0, 'follow_location' => 0, 'ignore_errors' => true, 'header' => "Content-Length: 0\r\n"],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'crypto_method' => \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
            'stream' => ['error_mode' => \StreamErrorMode::Silent], // a failure is the exception below, not a PHP warning in the log
        ]);
        $body = file_get_contents($url, false, $context, 0, 4096);

        return false === $body ? throw new \RuntimeException('The identity provider does not answer.') : $body;
    }
}
