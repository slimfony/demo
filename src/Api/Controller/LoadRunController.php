<?php

declare(strict_types=1);

namespace Demo\Api\Controller;

use Demo\Imports\LoadEndpoint;
use Demo\Imports\LoadRunRepository;
use Demo\Imports\UuidGenerator;
use Demo\Infrastructure\SharedCache;
use Doctrine\DBAL\Connection;
use Slimfony\Core\Database\Retry;
use Slimfony\Core\Exception\HttpException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page's "Try it": `POST` asks for a run of requests to one endpoint (the generator service sends them), `GET` is the latest
 * run and where it stands. One run at a time: while one is going the answer to a `POST` is 409.
 */
final readonly class LoadRunController
{
    private const int MAX_REQUESTS = 200_000;
    private const string CACHE_KEY = 'demo.load.latest';

    public function __construct(
        private LoadRunRepository $runs,
        private Retry $retry,
        private UuidGenerator $uuids,
        private SharedCache $cache,
    ) {}

    public function __invoke(Request $request): Response
    {
        return $request->isMethod('POST') ? $this->start($request) : $this->latest();
    }

    private function start(Request $request): Response
    {
        $input = json_decode($request->getContent(), true, 4);
        $input = \is_array($input) ? $input : [];
        $requests = \is_int($input['requests'] ?? null) ? $input['requests'] : 0;
        $endpoint = LoadEndpoint::tryFrom(\is_string($input['endpoint'] ?? null) ? $input['endpoint'] : '');
        if ($requests < 1 || $requests > self::MAX_REQUESTS || null === $endpoint) {
            throw new HttpException(400, 'The run needs requests (1-200000) and an endpoint of ' . implode(', ', array_column(LoadEndpoint::cases(), 'value')) . '.');
        }

        $id = $this->uuids->v4();
        if (!$this->retry->transactional(fn(Connection $connection): bool => $this->runs->create($connection, $id, $requests, $endpoint))) {
            throw new HttpException(409, 'A run is still going.');
        }

        $this->cache->forget(self::CACHE_KEY); // the page's next look must show this run

        return new JsonResponse(['id' => $id], 202, ['Cache-Control' => 'no-store']);
    }

    private function latest(): Response
    {
        // the page asks every half second: shared for one second
        $body = $this->cache->remember(self::CACHE_KEY, 1, fn(): array => [
            'run' => $this->retry->read(fn(Connection $connection): ?array => $this->runs->latest($connection)),
            'at' => time(),
        ]);

        return new JsonResponse($body, headers: ['Cache-Control' => 'no-store']);
    }
}
