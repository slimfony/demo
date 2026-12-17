<?php

declare(strict_types=1);

namespace Demo\Api\Controller;

use Demo\Imports\RateLimiter;
use Demo\Infrastructure\Idp\HttpTokenSource;
use Slimfony\Core\Http\Attributes;
use Slimfony\Core\Http\ProblemResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the page rotate the identity provider's signing key. The next token carries a key id the api has never seen:
 * it fetches the provider's key document again (at most once every two seconds) and goes on.
 */
final readonly class DemoRotateController
{
    public function __construct(
        private HttpTokenSource $tokens,
        private RateLimiter $limit,
    ) {}

    public function __invoke(Request $request): Response
    {
        $id = $request->attributes->get(Attributes::REQUEST_ID);
        $requestId = \is_string($id) ? $id : null;

        $wait = $this->limit->retryAfter($request->getClientIp() ?? 'unknown');
        if (null !== $wait) {
            return new ProblemResponse(429, $requestId, 'Too many rotations. Wait a moment.', ['Retry-After' => (string) $wait]);
        }

        try {
            return new JsonResponse(['kid' => $this->tokens->rotate()], headers: ['Cache-Control' => 'no-store']);
        } catch (\RuntimeException) {
            return new ProblemResponse(503, $requestId, 'The identity provider does not answer.');
        }
    }
}
