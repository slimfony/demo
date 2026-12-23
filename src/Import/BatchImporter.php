<?php

declare(strict_types=1);

namespace Demo\Import;

use Demo\Camt\CamtParser;
use Demo\Camt\Statement;
use Demo\Camt\StatementRejected;
use Demo\Camt\StatementRules;
use Demo\Chaos\Chaos;
use Demo\Chaos\NoChaos;
use Demo\Imports\ImportMode;
use Demo\Imports\ImportSource;
use Demo\Imports\LockOrder;
use Demo\Imports\RejectedUpload;
use Doctrine\DBAL\Connection;
use Slimfony\Core\Database\Retry;
use Slimfony\Core\Observability\Histogram;

/**
 * Imports one uploaded ZIP.
 *
 * - `partial`: every statement is its own transaction. A bad statement is rolled back and recorded; the others stay.
 * - `strict`: the ZIP is one transaction and each statement has a savepoint. All the statements are tried so every
 *   mistake is reported, and if there was any, the whole ZIP is rolled back (the good statements too).
 *
 * In both modes a transaction that the database ends because of a deadlock is run again by `Retry::transactional()`.
 */
final readonly class BatchImporter
{
    private const string SAVEPOINT = 'statement';

    public function __construct(
        private ImportRepository $batches,
        private ArchiveReader $archives,
        private CamtParser $parser,
        private StatementRules $rules,
        private StatementWriter $writer,
        private Retry $retry,
        private Chaos $chaos = new NoChaos(),
        private ?Histogram $stages = null, // import_stage_seconds{stage}: where the time of a batch goes
    ) {}

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function timed(string $stage, \Closure $work): mixed
    {
        $start = hrtime(true);
        try {
            return $work();
        } finally {
            $this->stages?->observe((hrtime(true) - $start) / 1e9, [$stage]);
        }
    }

    /**
     * @param \Closure(): void $claimed called once the batch is this worker's, before any work (not for a repeated delivery)
     *
     * @return ImportResult|null null when the batch was not waiting for this worker (a repeated delivery) or another one took it over meanwhile: the message is only acknowledged
     */
    #[\NoDiscard]
    public function import(string $batchId, string $worker, \Closure $claimed = static function (): void {}): ?ImportResult
    {
        $batch = $this->timed('claim', fn(): ?array => $this->batches->claim($batchId, $worker));
        if (null === $batch) {
            return null;
        }

        try {
            $claimed();
            $this->chaos->strike(); // normally nothing; the demo's chaos switch can kill this process right here

            return $this->run($batchId, $batch);
        } catch (ClaimLost) { // this worker was too slow and counted as dead: the batch is the other one's now
            return null;
        } catch (\Throwable $e) { // for example a deadlock that outlasted every retry: the broker will deliver the message again
            $this->batches->release($batchId, $batch['claim']);

            throw $e;
        }
    }

    /**
     * Ends a batch that could not be imported after every delivery the broker allows: it becomes `failed`, with the reason on record.
     *
     * @return bool false when another worker is on it, or has finished it
     */
    #[\NoDiscard]
    public function giveUp(string $batchId, int $attempts, \Throwable $cause): bool
    {
        return $this->batches->giveUp($batchId, $attempts, new \ReflectionClass($cause)->getShortName());
    }

    /**
     * @param array{claim: string, mode: string, source: string, lock_order: string, bytes: string} $batch
     */
    private function run(string $batchId, array $batch): ImportResult
    {
        $started = hrtime(true);
        $mode = ImportMode::from($batch['mode']);
        $order = LockOrder::from($batch['lock_order']);
        $source = ImportSource::from($batch['source']);

        try {
            $files = $this->timed('unzip', fn(): array => $this->archives->read($batch['bytes'], $source->limits()));
        } catch (RejectedUpload $e) {
            $this->batches->finish($batchId, $batch['claim'], BatchStatus::Failed, 0, [new StatementRejected($e->reason, '*', $e->getMessage())]);

            return new ImportResult($batchId, $mode, $source, BatchStatus::Failed, 0, 0, 0, 0, (hrtime(true) - $started) / 1e9, [$e->reason => 1]);
        }

        // read and check everything that needs no database first
        [$statements, $errors] = $this->timed('parse', function () use ($files): array {
            $statements = [];
            $errors = [];
            foreach ($files as $name => $xml) {
                try {
                    $statement = $this->parser->parse($xml, $name);
                    $this->rules->check($statement);
                    $statements[] = $statement;
                } catch (StatementRejected $e) {
                    $errors[] = $e;
                }
            }

            return [$statements, $errors];
        });

        [$ok, $entries, $errors, $rolledBack] = $this->timed('write', fn(): array => ImportMode::Strict === $mode
            ? $this->strict($batchId, $batch['claim'], $statements, $errors)
            : $this->partial($batchId, $batch['claim'], $statements, $errors, $order));

        $finishStart = hrtime(true);
        $failed = $errors
            |> array_filter(?, static fn(StatementRejected $e): bool => StatementRejected::ROLLED_BACK !== $e->reason)
            |> \count(...);
        $status = ImportMode::Strict === $mode && $failed > 0 ? BatchStatus::Failed : BatchStatus::Done;
        $this->batches->finish($batchId, $batch['claim'], $status, $failed, $errors);
        $this->stages?->observe((hrtime(true) - $finishStart) / 1e9, ['finish']);

        $reasons = $errors
            |> array_map(static fn(StatementRejected $error): string => $error->reason, ?)
            |> array_count_values(...);

        return new ImportResult($batchId, $mode, $source, $status, $ok, $failed, $rolledBack, $entries, (hrtime(true) - $started) / 1e9, $reasons);
    }

    /**
     * @param list<Statement>         $statements
     * @param list<StatementRejected> $errors
     *
     * @return array{int, int, list<StatementRejected>, int} statements booked, entries booked, all errors, rolled back
     */
    private function partial(string $batchId, string $claim, array $statements, array $errors, LockOrder $order): array
    {
        $ok = 0;
        $entries = 0;
        $already = $this->batches->bookedStatements($batchId); // non-empty only when an earlier run of this batch was cut short
        foreach ($statements as $statement) {
            if (isset($already[$statement->id])) {
                ++$ok;

                continue;
            }
            try {
                $entries += $this->retry->transactional(fn(Connection $connection): int => $this->writer->write($connection, $statement, $batchId, $claim, $order));
                ++$ok;
            } catch (StatementRejected $e) { // this statement was rolled back; the next one is a new transaction
                $errors[] = $e;
            }
        }

        return [$ok, $entries, $errors, 0];
    }

    /**
     * @param list<Statement>         $statements
     * @param list<StatementRejected> $errors
     *
     * @return array{int, int, list<StatementRejected>, int}
     */
    private function strict(string $batchId, string $claim, array $statements, array $errors): array
    {
        try {
            $entries = $this->retry->transactional(function (Connection $connection) use ($batchId, $claim, $statements, $errors): int {
                $this->writer->lockInOrder($connection, $statements); // a fixed order of locks: the ZIP waits for its turn instead of deadlocking
                $booked = [];
                $bad = $errors;
                $entries = 0;
                foreach ($statements as $statement) {
                    $connection->createSavepoint(self::SAVEPOINT);
                    try {
                        $entries += $this->writer->write($connection, $statement, $batchId, $claim, LockOrder::Sorted, locked: true);
                        $connection->releaseSavepoint(self::SAVEPOINT);
                        $booked[] = $statement;
                    } catch (StatementRejected $e) {
                        $connection->rollbackSavepoint(self::SAVEPOINT); // only this statement is undone; the rest can still report their own problems
                        $bad[] = $e;
                    }
                }
                if ([] !== $bad) {
                    throw new ZipRolledBack($bad, array_map(
                        static fn(Statement $s): StatementRejected => new StatementRejected(StatementRejected::ROLLED_BACK, $s->file, 'This statement was fine; it was rolled back because another statement in the ZIP was not.', $s->id),
                        $booked,
                    ));
                }

                return $entries;
            });
        } catch (ZipRolledBack $e) { // the transaction ended with a rollback: nothing of this ZIP is in the database
            return [0, 0, [...$e->errors, ...$e->innocent], \count($e->innocent)];
        }

        return [\count($statements), $entries, [], 0];
    }
}
