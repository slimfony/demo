<?php

declare(strict_types=1);

namespace Demo\Infrastructure\Mercure;

use Demo\Events\EventPublisher;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Writes every log line to the real logger and also sends the important ones (info and above) to the page's log view.
 * Only a short list of harmless context keys goes along: what is in a log line is not automatically fit for every visitor.
 */
final class TeeLogger extends AbstractLogger
{
    private const array SHOWN = ['batch_id' => true, 'worker' => true, 'mode' => true, 'status' => true, 'booked' => true, 'rejected' => true, 'rolled_back' => true, 'count' => true, 'attempt' => true, 'reason' => true];
    private const array LEVELS = [LogLevel::INFO, LogLevel::NOTICE, LogLevel::WARNING, LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    public function __construct(
        private readonly LoggerInterface $inner,
        private readonly EventPublisher $events,
        private readonly string $service,
    ) {}

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->inner->log($level, $message, $context);

        if (!\is_string($level) || !\in_array($level, self::LEVELS, true)) {
            return;
        }
        $shown = array_filter(array_intersect_key($context, self::SHOWN), is_scalar(...));
        $this->events->publish('log', ['level' => $level, 'service' => $this->service, 'message' => (string) $message] + $shown);
    }
}
