<?php

declare(strict_types=1);

namespace Demo\Tests\Outbox;

use Demo\Camt\StatementGenerator;
use Demo\Import\ImportRepository;
use Demo\Imports\Archive;
use Demo\Imports\BatchRepository;
use Demo\Imports\ImportMode;
use Demo\Imports\ImportSource;
use Demo\Outbox\StaleBatchSweeper;
use Demo\Tests\Support\PostgresTestCase;
use Slimfony\Core\Database\Retry;

/** No batch is forgotten: one that has waited too long is announced again, one that is fine is left alone. */
final class StaleBatchSweeperTest extends PostgresTestCase
{
    private function batch(string $status, string $age): string
    {
        $bytes = new StatementGenerator()->zip(new StatementGenerator()->files(1, 1));
        $id = '6f9619ff-8b86-4d11-b42d-' . str_pad((string) random_int(1, 999_999_999_999), 12, '0', \STR_PAD_LEFT);
        new BatchRepository()->insertAccepted($this->connection, $id, new Archive($bytes, hash('sha256', $bytes), 1), ImportMode::Partial, ImportSource::Jwt, null, null);
        $this->connection->executeStatement(
            "UPDATE batches SET status = ?, created_at = now() - ?::interval, started_at = CASE WHEN ? = 'running' THEN now() - ?::interval ELSE NULL END WHERE id = ?",
            [$status, $age, $status, $age, $id],
        );
        $this->connection->executeStatement('DELETE FROM outbox'); // only what the sweeper adds counts

        return $id;
    }

    public function testABatchThatHasWaitedTooLongIsAnnouncedAgainOnceAndOnlyOnce(): void
    {
        $forgotten = $this->batch('queued', '5 minutes');
        $fresh = $this->batch('queued', '5 seconds');
        $sweeper = new StaleBatchSweeper(new Retry($this->connection), 120);

        self::assertSame(1, $sweeper->sweep());
        self::assertSame($forgotten, $this->connection->fetchOne("SELECT payload->>'batch_id' FROM outbox"));
        self::assertSame(0, $sweeper->sweep(), 'it is not announced every ten seconds, only again after another delay');
        self::assertSame(1, $this->rows('outbox'));
        self::assertNull($this->connection->fetchOne('SELECT reannounced_at FROM batches WHERE id = ?', [$fresh]), 'a batch that is only a few seconds old is left alone');
    }

    public function testABatchAWorkerAbandonedWhileRunningIsAnnouncedAgainButFinishedOnesAreNot(): void
    {
        $abandoned = $this->batch('running', '5 minutes');
        $this->batch('done', '5 minutes');
        $this->batch('failed', '5 minutes');

        self::assertSame(1, new StaleBatchSweeper(new Retry($this->connection), 120)->sweep());
        self::assertSame($abandoned, $this->connection->fetchOne("SELECT payload->>'batch_id' FROM outbox"));
    }

    public function testAGivenUpBatchIsFailedOnRecord(): void
    {
        $id = $this->batch('queued', '1 minute');

        self::assertTrue(new ImportRepository($this->connection)->giveUp($id, 5, 'DeadlockException'));

        self::assertSame('failed', $this->connection->fetchOne('SELECT status FROM batches WHERE id = ?', [$id]));
        self::assertSame('gave_up', $this->connection->fetchOne('SELECT reason FROM import_errors WHERE batch_id = ?', [$id]));
        self::assertSame(0, new StaleBatchSweeper(new Retry($this->connection), 1)->sweep(), 'a failed batch is finished: nobody announces it again');
    }

    /** A finished batch with a statement, an entry and a rejection, finished the given time ago. */
    private function finishedBatch(string $status, string $finishedAgo): string
    {
        $id = $this->batch($status, $finishedAgo);
        $this->connection->executeStatement('UPDATE batches SET finished_at = now() - ?::interval, payload = NULL WHERE id = ?', [$finishedAgo, $id]);
        $this->connection->executeStatement(
            "INSERT INTO statements (batch_id, statement_id, iban, currency, period_from, period_to, opening_balance, closing_balance)
             SELECT ?, ?, iban, 'EUR', now(), now(), 0, 10 FROM accounts LIMIT 1",
            [$id, 'S-' . $id],
        );
        $this->connection->executeStatement("INSERT INTO entries (statement_pk, entry_ref, booking_date, amount, cdt_dbt) SELECT id, 'E1', current_date, 10, 'CRDT' FROM statements WHERE batch_id = ?", [$id]);
        $this->connection->executeStatement("INSERT INTO import_errors (batch_id, file, reason) VALUES (?, 'a.xml', 'balance_mismatch')", [$id]);

        return $id;
    }

    public function testFinishedBatchesBeyondTheRetentionAreDeletedWithEverythingTheyHold(): void
    {
        $old = $this->finishedBatch('done', '3 days');
        $oldFailed = $this->finishedBatch('failed', '3 days');
        $recent = $this->finishedBatch('done', '2 hours');
        $open = $this->batch('queued', '3 days'); // old, but not finished: the sweeper's business, not the retention's
        $this->connection->executeStatement("INSERT INTO import_runs (id, zips, fault_rate, mode, accounts, lock_order, status, created_at) VALUES (gen_random_uuid(), 1, 0, 'partial', 1, 'sorted', 'uploaded', now() - interval '3 days'), (gen_random_uuid(), 1, 0, 'partial', 1, 'sorted', 'uploaded', now())");
        $this->connection->executeStatement("INSERT INTO import_run_items (run_id, idx, batch_id, via, http_status) SELECT id, 0, NULL, 'jwt', 202 FROM import_runs");
        $this->connection->executeStatement("INSERT INTO load_runs (id, requests, endpoint, status, created_at) VALUES (gen_random_uuid(), 1, '/healthz', 'done', now() - interval '3 days'), (gen_random_uuid(), 1, '/healthz', 'done', now())");
        $this->connection->executeStatement("INSERT INTO outbox (topic, payload, created_at, published_at) VALUES ('t', '{}', now() - interval '3 days', now() - interval '3 days'), ('t', '{}', now() - interval '3 days', NULL), ('t', '{}', now(), now())");

        self::assertSame(2, new StaleBatchSweeper(new Retry($this->connection), 120, 24)->prune());

        self::assertEqualsCanonicalizing([$recent, $open], $this->connection->fetchFirstColumn('SELECT id FROM batches'));
        self::assertSame(1, $this->rows('statements'), 'the statements of a deleted batch go with it');
        self::assertSame(1, $this->rows('entries'), 'and their entries');
        self::assertSame(1, $this->rows('import_errors'));
        self::assertSame(1, $this->rows('import_runs'), 'an old run goes, with its items');
        self::assertSame(1, $this->rows('import_run_items'));
        self::assertSame(1, $this->rows('load_runs'));
        self::assertSame([1, 1], [$this->rows('outbox', 'published_at IS NULL'), $this->rows('outbox', 'published_at IS NOT NULL')], 'a message that is still to be published is never deleted');
        self::assertNotContains($old, $this->connection->fetchFirstColumn('SELECT id FROM batches'));
        self::assertNotContains($oldFailed, $this->connection->fetchFirstColumn('SELECT id FROM batches'));
    }

    public function testNothingIsDeletedWithoutARetention(): void
    {
        $this->finishedBatch('done', '30 days');

        self::assertSame(0, new StaleBatchSweeper(new Retry($this->connection), 120, 0)->prune());
        self::assertSame(1, $this->rows('batches'));
    }

    public function testOnlyABoundedNumberOfBatchesGoInOneTick(): void
    {
        $this->connection->executeStatement("INSERT INTO batches (id, sha256, mode, source, status, size_bytes, entries, finished_at) SELECT gen_random_uuid(), 'x', 'partial', 'jwt', 'done', 0, 0, now() - interval '3 days' FROM generate_series(1, 250)");
        $sweeper = new StaleBatchSweeper(new Retry($this->connection), 120, 24);

        self::assertSame(200, $sweeper->prune(), 'the tick stays short');
        self::assertSame(50, $sweeper->prune(), 'the next one goes on');
        self::assertSame(0, $this->rows('batches'));
    }
}
