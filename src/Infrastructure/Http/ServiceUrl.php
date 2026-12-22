<?php

declare(strict_types=1);

namespace Demo\Infrastructure\Http;

use Slimfony\Core\Exception\ConfigurationException;
use Uri\Rfc3986\Uri;

/**
 * The base address of a service the demo talks to (the API, Prometheus, the NATS monitor, the identity provider, the Mercure hub),
 * parsed once at start-up (RFC 3986): an absolute http or https URL with a host, without user info, query or fragment. A wrong
 * setting fails the process at boot, not the first request. The addresses of requests are built from it by the URI parser,
 * so a path or a query is encoded once and correctly instead of being glued together as text.
 */
final readonly class ServiceUrl
{
    private Uri $base;

    /**
     * @param string $setting the name of the setting, for the error message (the value itself is not repeated: it could hold a password)
     */
    public function __construct(string $setting, string $url)
    {
        $uri = Uri::parse($url);
        if (null === $uri || !\in_array($uri->getScheme(), ['http', 'https'], true) || \in_array($uri->getHost(), [null, ''], true)
            || null !== $uri->getUserInfo() || null !== $uri->getQuery() || null !== $uri->getFragment()) {
            throw new ConfigurationException($setting . ' must be an absolute http or https URL with a host, and without user, query or fragment.');
        }
        $this->base = $uri->withPath(rtrim($uri->getRawPath(), '/'));
    }

    /**
     * @param string                $path  appended to the base path, starting with `/` (or empty for the base itself)
     * @param array<string, string> $query encoded here (RFC 3986)
     */
    public function to(string $path = '', array $query = []): string
    {
        return $this->base
            ->withPath($this->base->getRawPath() . $path)
            ->withQuery([] === $query ? null : http_build_query($query, encoding_type: \PHP_QUERY_RFC3986))
            ->toString();
    }
}
