<?php

declare(strict_types=1);

namespace Demo\Infrastructure\Prometheus;

use Demo\Infrastructure\Http\ServiceUrl;

final readonly class HttpPrometheusQuery implements PrometheusQuery
{
    public function __construct(
        private ServiceUrl $prometheus,
        private float $timeoutSeconds = 1.0,
    ) {}

    #[\Override]
    public function value(string $promql): ?float
    {
        $context = stream_context_create([
            'http' => ['timeout' => $this->timeoutSeconds, 'follow_location' => 0],
            'stream' => ['error_mode' => \StreamErrorMode::Silent], // Prometheus away means "no data", not a warning per poll
        ]);
        $body = file_get_contents($this->prometheus->to('/api/v1/query', ['query' => $promql]), false, $context, 0, 65_536);
        if (false === $body) {
            return null;
        }

        try {
            $answer = json_decode($body, true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $data = \is_array($answer) ? ($answer['data'] ?? null) : null;
        $result = \is_array($data) ? ($data['result'] ?? null) : null;
        $first = \is_array($result) ? array_first($result) : null;
        $pair = \is_array($first) ? ($first['value'] ?? null) : null;
        $value = \is_array($pair) ? ($pair[1] ?? null) : null;

        return \is_string($value) && is_numeric($value) && is_finite((float) $value) ? (float) $value : null; // "NaN" means no data
    }
}
