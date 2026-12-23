<?php

declare(strict_types=1);

namespace Demo\Import;

use Basis\Nats\Consumer\Consumer;
use Basis\Nats\Message\Payload;
use Demo\Events\EventPublisher;
use Psr\Log\LoggerInterface;
use Slimfony\Core\Observability\Counter;
use Slimfony\Core\Observability\Histogram;
use Slimfony\Core\Observability\ProcessMetricsEndpoint;

/**
 * One turn of an importer's loop: ask the stream for a batch, import it, count and announce the result, answer Prometheus.
 * A message is acknowledged only after its batch is imported; if the import throws, the message comes back later.
 */
final readonly class ImporterWorker
{
    public function __construct(
        private Consumer $consumer,
        private BatchImporter $importer,
        private ProcessMetricsEndpoint $endpoint,
        private EventPublisher $events,
        private LoggerInterface $logger,
        private string $worker,
        private Counter $batches,
        private Counter $statements,
        private Counter $rejections,
        private Counter $entries,
        private Counter $failures,
        private Counter $deadLettered,
        private Histogram $duration,
        private Histogram $stages, // the same import_stage_seconds as the importer's, for the stage 'events'
    ) {}

    /** @param array<string, bool|float|int|string|null> $data */
    private function publish(string $type, array $data): void
    {
        $start = hrtime(true);
        $this->events->publish($type, $data);
        $this->stages->observe((hrtime(true) - $start) / 1e9, ['events']);
    }

    public function tick(): bool
    {
        try {
            $this->consumer->handle($this->handle(...), null, true);
        } catch (\Throwable $e) {
            $this->failures->inc();
            $this->logger->error('Importing failed, the batch will be delivered again', ['exception' => $e, 'worker' => $this->worker]);
            usleep(500_000);
        }
        $this->endpoint->serve();

        return true;
    }

    /** The broker delivers a message this many times at most (the consumer is set up with it); after the last failed delivery the batch is given up. */
    public const int MAX_DELIVER = 5;

    private function handle(Payload $payload, ?string $replyTo = null): void
    {
        $message = json_decode($payload->body, true);
        $batchId = \is_array($message) && \is_string($message['batch_id'] ?? null) ? $message['batch_id'] : null;
        if (null === $batchId) {
            $this->logger->warning('A message without a batch id was dropped', ['worker' => $this->worker]);

            return;
        }

        try {
            // announced once the batch is ours: a repeated delivery of a finished batch must not flip its tile back to importing
            $result = $this->importer->import($batchId, $this->worker, fn() => $this->publish('batch', ['id' => $batchId, 'state' => BatchStatus::Running->value, 'worker' => $this->worker]));
        } catch (\Throwable $e) {
            $delivered = DeliveryCount::fromReplySubject($replyTo);
            if ($delivered < self::MAX_DELIVER) {
                throw $e; // not acknowledged: the broker delivers it again
            }
            // the last delivery failed too: the batch ends as failed, on record, and the message is acknowledged
            if (!$this->importer->giveUp($batchId, $delivered, $e)) {
                $this->logger->warning('The last delivery failed, but another worker has the batch', ['batch_id' => $batchId, 'worker' => $this->worker, 'exception' => $e]);

                return;
            }
            $this->deadLettered->inc();
            $this->logger->error('A batch was given up after the last delivery', ['batch_id' => $batchId, 'worker' => $this->worker, 'attempt' => $delivered, 'exception' => $e]);
            $this->publish('batch', ['id' => $batchId, 'state' => BatchStatus::Failed->value, 'worker' => $this->worker, 'ok' => 0, 'failed' => 0, 'rolled_back' => 0, 'ms' => 0]);

            return;
        }
        if (null === $result) {
            $this->logger->info('Batch taken by another worker, message acknowledged', ['batch_id' => $batchId, 'worker' => $this->worker]);

            return;
        }

        $this->batches->inc([$result->mode->value, $result->source->value, $result->status->value]);
        $this->statements->inc(['booked'], $result->statementsOk);
        $this->statements->inc(['rejected'], $result->statementsFailed);
        $this->statements->inc(['rolled_back'], $result->rolledBack);
        $this->entries->inc(by: $result->entries);
        foreach ($result->reasons as $reason => $count) {
            $this->rejections->inc([$reason], $count);
        }
        $this->duration->observe($result->seconds);
        $this->logger->info('Batch imported', [
            'batch_id' => $batchId, 'worker' => $this->worker, 'mode' => $result->mode->value, 'status' => $result->status->value,
            'booked' => $result->statementsOk, 'rejected' => $result->statementsFailed, 'rolled_back' => $result->rolledBack,
        ]);
        $this->publish('batch', [
            'id' => $batchId, 'state' => $result->status->value, 'worker' => $this->worker, 'mode' => $result->mode->value, 'source' => $result->source->value,
            'ok' => $result->statementsOk, 'failed' => $result->statementsFailed, 'rolled_back' => $result->rolledBack, 'ms' => (int) round($result->seconds * 1000),
        ]);
    }
}
