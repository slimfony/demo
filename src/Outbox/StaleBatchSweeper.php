<?php

declare(strict_types=1);

namespace Demo\Outbox;

use Demo\Imports\BatchRepository;
use Doctrine\DBAL\Connection;
use Slimfony\Core\Database\Retry;

/**
 * Makes sure no batch is forgotten. A batch that has waited (or been "running") for too long gets a new outbox row, so
 * the relay announces it again. Whatever went wrong on the way (the broker dropped the message after too many failed
 * deliveries, an importer died with it, the stream was lost), the database still knows the batch is not finished.
 *
 * Announcing a batch twice is harmless: an importer that finds it taken or finished only acknowledges the message.
 * The delay must be longer than the importers' own timeouts (60 seconds for a delivery, 75 for an abandoned batch),
 * or the sweeper would announce a batch while it is still being worked on and the importer would take no notice of it
 * (the batch would then wait for the next announcement). A killed importer's batch is back about one delay (and up to
 * one sweep tick, ten seconds) after it was started.
 *
 * The same tick forgets what is old: finished batches (with their statements, entries and errors), finished runs and
 * published outbox rows are deleted after `$retentionHours`, a bounded number per tick so the tick stays short.
 * A statement that is forgotten is not recognised as a duplicate any more: a real service would keep the statement ids.
 */
final class StaleBatchSweeper
{
    /** The most batches (and, each, the runs and the outbox rows) deleted in one tick. */
    private const int PRUNE_LIMIT = 200;

    /**
     * @param int $retentionHours how long finished batches and runs are kept; 0 keeps them for good
     */
    public function __construct(
        private readonly Retry $retry,
        private int $afterSeconds = 80 { set => $value >= 1 ? $value : throw new \InvalidArgumentException('The delay must be at least one second.'); },
        private int $retentionHours = 24 { set => $value >= 0 ? $value : throw new \InvalidArgumentException('The retention must not be negative.'); },
    ) {}

    /**
     * @return int the number of batches announced again
     */
    public function sweep(): int
    {
        return $this->retry->transactional(fn(Connection $connection): int => (int) $connection->executeStatement(
            'WITH stale AS (
                UPDATE batches SET reannounced_at = now()
                WHERE status IN (\'queued\', \'running\') AND COALESCE(reannounced_at, started_at, created_at) < now() - make_interval(secs => ?)
                RETURNING id, source, mode
             )
             INSERT INTO outbox (topic, payload)
             SELECT ?, jsonb_build_object(\'batch_id\', id, \'source\', source, \'mode\', mode) FROM stale',
            [$this->afterSeconds, BatchRepository::ACCEPTED_TOPIC],
        ), true); // idempotent: running it twice only announces a batch once more
    }

    /**
     * Deletes the oldest finished batches and runs beyond the retention. Statements go with their batch and entries with their statement.
     * A finished batch has no ZIP any more, so nothing is lost that the importers could still need.
     *
     * @return int the number of batches deleted
     */
    public function prune(): int
    {
        if (0 === $this->retentionHours) {
            return 0;
        }

        return $this->retry->transactional(function (Connection $connection): int {
            $batches = (int) $connection->executeStatement(
                'WITH old AS (
                    SELECT id FROM batches WHERE status IN (\'done\', \'failed\') AND finished_at < now() - make_interval(hours => ?)
                    ORDER BY finished_at LIMIT ? FOR UPDATE SKIP LOCKED
                 ), gone_errors AS (DELETE FROM import_errors WHERE batch_id IN (SELECT id FROM old)),
                 gone_statements AS (DELETE FROM statements WHERE batch_id IN (SELECT id FROM old))
                 DELETE FROM batches WHERE id IN (SELECT id FROM old)',
                [$this->retentionHours, self::PRUNE_LIMIT],
            );
            foreach (['import_runs', 'load_runs'] as $table) { // the items of an import run go with it
                $connection->executeStatement(
                    "DELETE FROM $table WHERE id IN (SELECT id FROM $table WHERE created_at < now() - make_interval(hours => ?) ORDER BY created_at LIMIT ?)",
                    [$this->retentionHours, self::PRUNE_LIMIT],
                );
            }

            $connection->executeStatement(
                'DELETE FROM outbox WHERE id IN (SELECT id FROM outbox WHERE published_at < now() - make_interval(hours => ?) ORDER BY published_at LIMIT ?)',
                [$this->retentionHours, self::PRUNE_LIMIT],
            );

            return $batches;
        }, true); // idempotent: deleting what is already gone changes nothing
    }
}
