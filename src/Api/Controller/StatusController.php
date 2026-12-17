<?php

declare(strict_types=1);

namespace Demo\Api\Controller;

use Demo\Infrastructure\SharedCache;
use Slimfony\Core\Health\ReadinessCheck;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Status of the services the demo depends on, with the time each check took. The api reports itself as up because it answered.
 * The checks (a database round trip and two HTTP calls with a timeout) run once a second, not once per visitor and poll.
 */
final readonly class StatusController
{
    private const string CACHE_KEY = 'demo.status';

    /**
     * @param list<ReadinessCheck> $checks
     */
    public function __construct(
        private array $checks,
        private SharedCache $cache,
    ) {}

    public function __invoke(Request $request): Response
    {
        $body = $this->cache->remember(self::CACHE_KEY, 1, function (): array {
            $services = [['name' => 'api', 'ok' => true, 'ms' => 0.0]];
            foreach ($this->checks as $check) {
                $start = hrtime(true);
                try {
                    $check->check();
                    $ok = true;
                } catch (\Throwable) {
                    $ok = false;
                }
                $services[] = ['name' => $check->name(), 'ok' => $ok, 'ms' => round((hrtime(true) - $start) / 1_000_000, 1)];
            }

            return ['services' => $services];
        });

        return new JsonResponse($body);
    }
}
