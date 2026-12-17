<?php

declare(strict_types=1);

namespace Demo\Api\Controller;

use Demo\Imports\RunRepository;
use Demo\Infrastructure\SharedCache;
use Doctrine\DBAL\Connection;
use Slimfony\Core\Database\Retry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The latest run and where every ZIP of it stands, straight from the database: what a page that was just opened (or reloaded)
 * needs to follow a run that is going on. The page asks every second: the answer is shared for one second (a new run clears it).
 */
final readonly class LatestRunController
{
    public const string CACHE_KEY = 'demo.import.latest';

    public function __construct(
        private RunRepository $runs,
        private Retry $retry,
        private SharedCache $cache,
    ) {}

    public function __invoke(Request $request): Response
    {
        $body = $this->cache->remember(self::CACHE_KEY, 1, function (): array {
            $latest = $this->retry->read(fn(Connection $connection): ?array => $this->runs->latest($connection));

            return ['run' => $latest['run'] ?? null, 'items' => $latest['items'] ?? [], 'at' => time()];
        });

        return new JsonResponse($body, headers: ['Cache-Control' => 'no-store']);
    }
}
