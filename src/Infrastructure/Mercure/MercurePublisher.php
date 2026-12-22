<?php

declare(strict_types=1);

namespace Demo\Infrastructure\Mercure;

use Demo\Events\EventPublisher;
use Demo\Infrastructure\Http\ServiceUrl;
use Firebase\JWT\JWT;

/**
 * Publishes events to the Mercure hub that runs inside the web server, so the page can follow them live.
 * The hub only accepts publishers that present a token signed with the shared key (read from a file, never from the repository).
 * An event that cannot be delivered is dropped: what the page shows is never more important than the work itself.
 */
final class MercurePublisher implements EventPublisher
{
    private const int TOKEN_SECONDS = 600;

    private string $token = '';
    private int $tokenExpires = 0;
    private ?\CurlHandle $handle = null;

    public function __construct(
        private readonly ServiceUrl $hub,
        #[\SensitiveParameter]
        private readonly string $key,
        private readonly string $topicPrefix = 'urn:demo:',
    ) {}

    #[\Override]
    public function publish(string $topic, array $data): void
    {
        // one handle for the life of the process: curl keeps the connection to the hub open between events, so an event costs a
        // request, not a connection (an importer sends three per batch)
        if (null === $this->handle) {
            $handle = curl_init($this->hub->to());
            if (false === $handle) {
                return; // curl could not even make a handle: the event is dropped like any other failure
            }
            $this->handle = $handle;
        }
        curl_setopt_array($this->handle, [
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => http_build_query(['topic' => $this->topicPrefix . $topic, 'data' => json_encode($data + ['at' => (int) (microtime(true) * 1000)], \JSON_THROW_ON_ERROR)]),
            \CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->token()],
            \CURLOPT_RETURNTRANSFER => true, // the answer (the id of the update) is not needed
            \CURLOPT_CONNECTTIMEOUT_MS => 500,
            \CURLOPT_TIMEOUT_MS => 500,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_NOSIGNAL => true,
        ]);
        curl_exec($this->handle); // a failure drops the event
    }

    private function token(): string
    {
        $now = time();
        if ($now >= $this->tokenExpires - 30) {
            $this->tokenExpires = $now + self::TOKEN_SECONDS;
            $this->token = JWT::encode(['mercure' => ['publish' => ['*']], 'exp' => $this->tokenExpires], $this->key, 'HS256');
        }

        return $this->token;
    }
}
