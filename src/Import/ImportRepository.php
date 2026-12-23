<?php

declare(strict_types=1);

namespace Demo\Import;

use Demo\Camt\StatementRejected;
use Doctrine\DBAL\Connection;

/**
 * The importer's view of the batches table.
 *
 * A worker that is slow for longer than `$abandonedAfterSeconds` (it waits for locks, its machine was paused) counts as dead and
 * another one takes its batch, but it may still be alive. So a claim is a fencing token (the moment the batch was taken): every
 * write names it (StatementWriter too), and a worker whose claim is not the current one changes nothing any more.
 */
final readonly class ImportRepository
{
    public function __construct(
        private Connection $connection,
        private int $abandonedAfterSeconds = self::ABANDONED_AFTER_SECONDS,
    ) {}

    /** Seconds beyond the broker's wait for an acknowledgement after which a batch that is still `running` is taken to be abandoned: far more than an import takes. */
    public const int GRACE_SECONDS = 15;

    /** The same for the broker's default wait of 60 seconds. */
    public const int ABANDONED_AFTER_SECONDS = 75;

    /**
     * Takes a batch for this worker: a queued one, or one that a worker started and then abandoned. Null when it is not available
     * (another worker is on it, or it is finished: this is a repeated delivery).
     *
     * @return array{claim: string, mode: string, source: string, lock_order: string, bytes: string}|null
     */
    #[\NoDiscard]
    public function claim(string $batchId, string $worker): ?array
    {
        $row = $this->connection->fetchAssociative(
            "UPDATE batches SET status = 'running', worker = ?, started_at = now() WHERE id = ? AND (status = 'queued' OR (status = 'running' AND started_at < now() - make_interval(secs => ?))) RETURNING started_at::text AS claim, mode, source, lock_order, payload",
            [$worker, $batchId, $this->abandonedAfterSeconds],
        );
        if (false === $row) {
            return null;
        }
        $payload = $row['payload']; // pdo_pgsql hands bytea over as a stream
        $bytes = \is_resource($payload) ? stream_get_contents($payload) : $payload;
        if (!\is_string($row['claim']) || !\is_string($row['mode']) || !\is_string($row['source']) || !\is_string($row['lock_order']) || !\is_string($bytes)) {
            throw new \UnexpectedValueException('A batch row does not have the expected column types.');
        }

        return ['claim' => $row['claim'], 'mode' => $row['mode'], 'source' => $row['source'], 'lock_order' => $row['lock_order'], 'bytes' => $bytes];
    }

    /**
     * Gives a batch back to the queue after a failure, so that the redelivered message finds it waiting.
     */
    public function release(string $batchId, string $claim): void
    {
        $this->connection->executeStatement("UPDATE batches SET status = 'queued', worker = NULL, started_at = NULL WHERE id = ? AND status = 'running' AND started_at = ?::timestamptz", [$batchId, $claim]);
    }

    /**
     * The batch could not be imported however often it was tried: it ends as failed, with the reason on record, instead of waiting forever.
     *
     * @return bool false when the batch is not waiting any more (another worker is on it, or has finished it): it is left alone
     */
    #[\NoDiscard]
    public function giveUp(string $batchId, int $attempts, string $cause): bool
    {
        return $this->connection->transactional(static function (Connection $connection) use ($batchId, $attempts, $cause): bool {
            if (1 !== $connection->executeStatement(self::CLOSE_SQL . " AND status = 'queued'", [BatchStatus::Failed->value, 0, $batchId])) {
                return false;
            }
            $connection->executeStatement(
                "INSERT INTO import_errors (batch_id, file, reason, detail) VALUES (?, '*', ?, ?)",
                [$batchId, StatementRejected::GAVE_UP, mb_substr(\sprintf('The importer gave up after %d attempts (%s).', $attempts, $cause), 0, 500)],
            );

            return true;
        });
    }

    /**
     * The ids of the statements of this batch that are already booked (a repeated run of the batch must not book them twice).
     *
     * @return array<string, true>
     */
    public function bookedStatements(string $batchId): array
    {
        return $this->connection->fetchFirstColumn('SELECT statement_id FROM statements WHERE batch_id = ?', [$batchId])
            |> array_filter(?, \is_string(...))
            |> array_fill_keys(?, true);
    }

    /**
     * Closes the batch and drops its ZIP (a finished batch is never read again; a repeated delivery of it is only acknowledged).
     * What was booked is counted from the database, which is the truth even when the batch was run more than once.
     */
    private const string CLOSE_SQL = <<<'SQL'
        UPDATE batches SET status = ?, statements_failed = ?, finished_at = now(), payload = NULL,
            statements_ok = (SELECT count(*) FROM statements WHERE batch_id = batches.id),
            statements_rolled_back = (SELECT count(*) FROM import_errors WHERE batch_id = batches.id AND reason = 'rolled_back'),
            entries_booked = (SELECT count(*) FROM entries WHERE statement_pk IN (SELECT id FROM statements WHERE batch_id = batches.id))
        WHERE id = ?
        SQL;

    /**
     * Ends the run: the rejections and the closed batch, in one transaction of their own, so the rejections stay when the statements
     * were rolled back. They replace what an earlier run of the batch wrote before it died: a rerun reports each rejection once.
     *
     * @param list<StatementRejected> $errors
     *
     * @throws ClaimLost
     */
    public function finish(string $batchId, string $claim, BatchStatus $status, int $statementsFailed, array $errors): void
    {
        $this->connection->transactional(static function (Connection $connection) use ($batchId, $claim, $status, $statementsFailed, $errors): void {
            $connection->executeStatement('DELETE FROM import_errors WHERE batch_id = ?', [$batchId]);
            if ([] !== $errors) { // a ZIP holds a few dozen files at most, so the parameters of the one INSERT stay far below the protocol's limit
                $parameters = [];
                foreach ($errors as $error) {
                    array_push($parameters, $batchId, $error->document, $error->statementId, $error->reason, mb_substr($error->getMessage(), 0, 500));
                }
                $connection->executeStatement(
                    'INSERT INTO import_errors (batch_id, file, statement_id, reason, detail) VALUES ' . implode(', ', array_fill(0, \count($errors), '(?, ?, ?, ?, ?)')),
                    $parameters,
                );
            }
            if (1 !== $connection->executeStatement(self::CLOSE_SQL . " AND status = 'running' AND started_at = ?::timestamptz", [$status->value, $statementsFailed, $batchId, $claim])) {
                throw new ClaimLost(); // and nothing of the above stays
            }
        });
    }
}
