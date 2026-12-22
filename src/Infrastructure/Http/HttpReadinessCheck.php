<?php

declare(strict_types=1);

namespace Demo\Infrastructure\Http;

use Slimfony\Core\Health\ReadinessCheck;

/**
 * A dependency is healthy when its HTTP health endpoint answers 2xx within the timeout (NATS monitoring, Prometheus).
 */
final readonly class HttpReadinessCheck implements ReadinessCheck
{
    /**
     * @param \Closure(string, float): int $status returns the HTTP status of a GET; by default a bounded stream request
     */
    public function __construct(
        private string $name,
        private string $url,
        private float $timeoutSeconds = 1.0,
        private \Closure $status = self::request(...),
    ) {}

    #[\Override]
    public function name(): string
    {
        return $this->name;
    }

    #[\Override]
    public function check(): void
    {
        $code = ($this->status)($this->url, $this->timeoutSeconds);
        if ($code < 200 || $code > 299) {
            throw new \RuntimeException(\sprintf('%s answered HTTP %d.', $this->name, $code));
        }
    }

    private static function request(string $url, float $timeout): int // @phpstan-ignore method.unused (the default of $status)
    {
        $context = stream_context_create([
            'http' => ['timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0],
            'stream' => ['error_mode' => \StreamErrorMode::Silent], // a failure is the exception below, not a PHP warning in the log
        ]);
        $body = file_get_contents($url, false, $context, 0, 4096);
        $status = array_first(http_get_last_response_headers() ?? []) ?? '';
        if (false === $body || 1 !== preg_match('#^HTTP/\S+\s+(\d{3})#', $status, $match)) {
            throw new \RuntimeException('No HTTP answer.');
        }

        return (int) $match[1];
    }
}
