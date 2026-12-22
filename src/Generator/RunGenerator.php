<?php

declare(strict_types=1);

namespace Demo\Generator;

use Demo\Camt\StatementGenerator;
use Demo\Idp\TokenKind;
use Demo\Imports\ImportSource;
use Demo\Imports\RunRepository;
use Demo\Infrastructure\Http\ServiceUrl;
use Demo\Infrastructure\Idp\HttpTokenSource;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Serves the runs the page asks for: takes the oldest waiting run, generates its ZIPs of statements and uploads them to the
 * API, one in twenty through the anonymous sandbox and the rest with a token, and writes down what the API answered for each.
 * The batches then go the usual way (outbox, relay, importers); the page follows them from the database.
 */
final readonly class RunGenerator
{
    private const int SANDBOX_EVERY = 20;
    private const int TOKEN_REFRESH_SECONDS = 240; // a demo token lives five minutes
    private const int STATEMENTS_PER_ZIP = 10;

    /**
     * @param \Closure(string, string, array<string, string>): array{int, string} $post url, body and headers in; status and body out
     * @param \Closure(): float                                                   $now  seconds since the epoch
     */
    public function __construct(
        private Connection $connection,
        private RunRepository $runs,
        private StatementGenerator $generator,
        private HttpTokenSource $tokens,
        private ServiceUrl $api,
        private ?LoggerInterface $logger = null,
        private \Closure $post = self::send(...),
        private \Closure $now = static function (): float {
            return microtime(true);
        },
    ) {}

    /**
     * @return bool true when a run was served, false when none was waiting
     */
    public function serveOne(): bool
    {
        $run = $this->runs->claim($this->connection);
        if (null === $run) {
            return false;
        }
        $this->logger?->info('A run starts', ['run' => $run['id'], 'zips' => $run['zips']]);

        $token = $this->tokens->token(TokenKind::Valid);
        $tokenAt = hrtime(true) / 1e9;
        // a statement id contains its seed and is unique in the database for good: the seeds of a run are its start in milliseconds
        // times a thousand (a run has at most a thousand ZIPs), so no two runs ever share one (the sandbox's sample seeds are far below)
        $seedBase = (int) (($this->now)() * 1000) * 1000;

        for ($index = 0; $index < $run['zips']; ++$index) {
            if (hrtime(true) / 1e9 - $tokenAt > self::TOKEN_REFRESH_SECONDS) {
                $token = $this->tokens->token(TokenKind::Valid);
                $tokenAt = hrtime(true) / 1e9;
            }
            $sandbox = 0 === $index % self::SANDBOX_EVERY;
            $zip = $this->generator->zip($this->generator->files($seedBase + $index, self::STATEMENTS_PER_ZIP, $run['fault_rate'], null, $run['accounts']));
            $url = $sandbox ? $this->api->to('/public/drop') : $this->api->to('/api/imports', ['mode' => $run['mode']->value, 'lock_order' => $run['lock_order']->value]);
            $headers = ['Content-Type' => 'application/zip'] + ($sandbox ? [] : ['Authorization' => 'Bearer ' . $token]);

            try {
                [$status, $body] = ($this->post)($url, $zip, $headers);
            } catch (\Throwable) {
                [$status, $body] = [0, ''];
            }
            $answer = json_decode($body, true, 4);
            $batchId = 202 === $status && \is_array($answer) && \is_string($answer['id'] ?? null) ? $answer['id'] : null;
            $this->runs->recordItem($this->connection, $run['id'], $index, $batchId, $sandbox ? ImportSource::Public : ImportSource::Jwt, $status);
        }

        $this->runs->finishUploading($this->connection, $run['id']);
        $this->logger?->info('A run is uploaded', ['run' => $run['id']]);

        return true;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{int, string}
     */
    private static function send(string $url, string $body, array $headers): array // @phpstan-ignore method.unused (the default of $post)
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", array_map(static fn(string $name, string $value): string => $name . ': ' . $value, array_keys($headers), $headers)),
                'content' => $body,
                'timeout' => 10.0,
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'stream' => ['error_mode' => \StreamErrorMode::Silent], // a failed upload is recorded with the status 0, not as a PHP warning
        ]);
        $response = file_get_contents($url, false, $context, 0, 65_536);
        $status = 1 === preg_match('#^HTTP/\S+ (\d{3})#', array_first(http_get_last_response_headers() ?? []) ?? '', $match) ? (int) $match[1] : 0;

        return [$status, false === $response ? '' : $response];
    }
}
