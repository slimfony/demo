<?php

declare(strict_types=1);

namespace Demo\Tests\Import;

use Demo\Camt\CamtParser;
use Demo\Camt\StatementGenerator;
use Demo\Camt\StatementRejected;
use Demo\Camt\StatementRules;
use Demo\Import\ArchiveReader;
use Demo\Import\BatchImporter;
use Demo\Import\BatchStatus;
use Demo\Import\ClaimLost;
use Demo\Import\ImportRepository;
use Demo\Import\StatementWriter;
use Demo\Imports\Archive;
use Demo\Imports\BatchRepository;
use Demo\Imports\ImportMode;
use Demo\Imports\ImportSource;
use Demo\Outbox\StaleBatchSweeper;
use Demo\Tests\Support\PostgresTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Slimfony\Core\Database\Retry;

/** A batch must never be left behind: not when a worker gives up, not when it dies, and a second run must not book anything twice. */
final class BatchRecoveryTest extends PostgresTestCase
{
    private StatementGenerator $generator;
    private ImportRepository $repository;
    private BatchImporter $importer;
    private CamtParser $parser;
    private StatementWriter $writer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->generator = new StatementGenerator();
        $this->repository = new ImportRepository($this->connection);
        $this->parser = new CamtParser(__DIR__ . '/../../schema/camt.053.001.02.xsd');
        $this->writer = new StatementWriter();
        $this->importer = new BatchImporter($this->repository, new ArchiveReader(), $this->parser, new StatementRules(), $this->writer, new Retry($this->connection));
    }

    /**
     * @param array<string, string> $files
     */
    private function queue(array $files): string
    {
        $bytes = $this->generator->zip($files);
        $id = '6f9619ff-8b86-4d11-b42d-' . str_pad((string) random_int(1, 999_999_999_999), 12, '0', \STR_PAD_LEFT);
        new BatchRepository()->insertAccepted($this->connection, $id, new Archive($bytes, hash('sha256', $bytes), \count($files)), ImportMode::Partial, ImportSource::Jwt, 'tester', 'k1');

        return $id;
    }

    private function batchStatus(string $id): string
    {
        $status = $this->connection->fetchOne('SELECT status FROM batches WHERE id = ?', [$id]);
        self::assertIsString($status);

        return $status;
    }

    public function testABatchThatAWorkerIsOnIsNotTakenButAnAbandonedOneIs(): void
    {
        $id = $this->queue($this->generator->files(1, 3));
        self::assertNotNull($this->repository->claim($id, 'w1'));

        self::assertNull($this->repository->claim($id, 'w2'), 'w1 is working on it');

        $this->connection->executeStatement("UPDATE batches SET started_at = now() - interval '2 minutes' WHERE id = ?", [$id]);
        self::assertNotNull($this->repository->claim($id, 'w2'), 'w1 started it two minutes ago and never finished: it is taken again');
    }

    public function testAWorkerWhoseBatchWasTakenOverChangesNothingAnyMore(): void
    {
        $id = $this->queue($this->generator->files(1, 3));
        $slow = $this->repository->claim($id, 'slow');
        self::assertNotNull($slow);
        $this->connection->executeStatement("UPDATE batches SET started_at = now() - interval '2 minutes' WHERE id = ?", [$id]);
        $current = $this->repository->claim($id, 'w2');
        self::assertNotNull($current);

        $this->repository->release($id, $slow['claim']);
        self::assertFalse($this->repository->giveUp($id, 5, 'DeadlockException'));
        try {
            $this->repository->finish($id, $slow['claim'], BatchStatus::Done, 0, [new StatementRejected(StatementRejected::DUPLICATE_STATEMENT, 'a.xml', 'late', 'S1')]);
            self::fail('The slow worker still believes the batch is its own.');
        } catch (ClaimLost) {
        }
        self::assertSame('running', $this->batchStatus($id));
        self::assertSame(0, $this->rows('import_errors'));

        $this->repository->finish($id, $current['claim'], BatchStatus::Done, 0, []);
        self::assertSame('done', $this->batchStatus($id));
    }

    public function testAnImportWhoseBatchIsTakenOverHalfWayStopsAndBooksNothing(): void
    {
        $id = $this->queue($this->generator->files(1, 3));

        $result = $this->importer->import($id, 'slow', function () use ($id): void { // it stalls right after it has taken the batch
            $this->connection->executeStatement("UPDATE batches SET started_at = now() - interval '2 minutes' WHERE id = ?", [$id]);
            self::assertNotNull($this->repository->claim($id, 'w2'));
        });

        self::assertNull($result);
        self::assertSame(0, $this->rows('statements'));
        self::assertSame(1, $this->rows('batches', "status = 'running' AND worker = 'w2'"));
    }

    public function testAFailureGivesTheBatchBackSoItIsNotLostWhenTheMessageComesAgain(): void
    {
        $id = $this->queue($this->generator->files(1, 3));
        $this->connection->executeStatement('DROP TABLE account_stats CASCADE'); // the first write of a statement fails for a reason the importer cannot fix

        try {
            (void) $this->importer->import($id, 'w1');
            self::fail('The failure should have reached the worker, so the message is not acknowledged.');
        } catch (DriverException) {
        }

        self::assertSame('queued', $this->batchStatus($id));
        self::assertSame(0, $this->rows('statements'));
    }

    public function testARunThatWasCutShortIsFinishedWithoutBookingAnythingTwice(): void
    {
        $files = $this->generator->files(1, 10);
        $id = $this->queue($files);

        // an earlier run booked the first statement and then its worker died
        $dead = $this->repository->claim($id, 'dead-worker');
        self::assertNotNull($dead);
        $first = $this->parser->parse(array_values($files)[0], 'statement-01.xml');
        new Retry($this->connection)->transactional(fn(Connection $connection): int => $this->writer->write($connection, $first, $id, $dead['claim']));
        $this->connection->executeStatement("UPDATE batches SET started_at = now() - interval '2 minutes' WHERE id = ?", [$id]);

        $result = $this->importer->import($id, 'w2');

        self::assertNotNull($result);
        self::assertSame(10, $result->statementsOk);
        self::assertSame(0, $this->rows('import_errors'), 'the statement that was already booked is not reported as a duplicate');
        self::assertSame(10, $this->rows('statements'));
        self::assertSame('done', $this->batchStatus($id));
    }

    public function testTheBatchOfAKilledImporterIsAnnouncedAndTakenAgainWithinHalfAMinuteOrSo(): void
    {
        // what compose.yaml sets: the broker waits 15 seconds for an acknowledgement, the importer gives a batch 15 more, the relay sweeps after 35
        $importers = new ImportRepository($this->connection, 15 + ImportRepository::GRACE_SECONDS);
        $sweeper = new StaleBatchSweeper(new Retry($this->connection), 35);
        $id = $this->queue($this->generator->files(1, 3));
        self::assertNotNull($importers->claim($id, 'killed'));

        $this->connection->executeStatement("UPDATE batches SET started_at = now() - interval '20 seconds' WHERE id = ?", [$id]);
        self::assertSame(0, $sweeper->sweep(), 'a batch an importer may still be working on is left alone');
        self::assertNull($importers->claim($id, 'w2'), 'and a second importer does not start on it');

        $this->connection->executeStatement("UPDATE batches SET started_at = now() - interval '36 seconds' WHERE id = ?", [$id]);
        self::assertSame(1, $sweeper->sweep(), 'once it can be taken, it is announced');
        self::assertNotNull($importers->claim($id, 'w2'), 'and the importer that gets the announcement takes it');
    }

    public function testAFinishedBatchKeepsNoZipAndAMessageThatComesAgainOnlyFindsItFinished(): void
    {
        $id = $this->queue($this->generator->files(1, 3));
        self::assertSame(1, $this->rows('batches', 'payload IS NOT NULL'), 'a waiting batch holds its ZIP');

        self::assertNotNull($this->importer->import($id, 'w1'));

        self::assertSame(1, $this->rows('batches', 'payload IS NULL'), 'a finished batch holds no ZIP');
        self::assertSame(3, $this->rows('statements'));
        self::assertNull($this->importer->import($id, 'w2'), 'the repeated delivery is acknowledged and nothing runs again');
        self::assertSame(3, $this->rows('statements'));
    }

    public function testABatchThatWasGivenUpAlsoDropsItsZip(): void
    {
        $id = $this->queue($this->generator->files(1, 3));

        self::assertTrue($this->repository->giveUp($id, 5, 'DeadlockException'));

        self::assertSame('failed', $this->batchStatus($id));
        self::assertSame(1, $this->rows('batches', 'payload IS NULL'));
    }

    public function testTheRejectionsOfABatchAreWrittenInOneGoAndReplacedByARerun(): void
    {
        $id = $this->queue($this->generator->files(1, 3));
        $run = function (array $errors) use ($id): void {
            $this->connection->executeStatement("UPDATE batches SET status = 'queued', payload = '' WHERE id = ?", [$id]);
            $batch = $this->repository->claim($id, 'w1');
            self::assertNotNull($batch);
            $this->repository->finish($id, $batch['claim'], BatchStatus::Done, \count($errors), $errors);
        };
        $run([
            new StatementRejected(StatementRejected::BALANCE_MISMATCH, 'a.xml', 'one', 'S1'),
            new StatementRejected(StatementRejected::SCHEMA_INVALID, 'b.xml', 'two'),
        ]);
        self::assertSame(2, $this->rows('import_errors'));
        self::assertSame(1, $this->rows('import_errors', 'statement_id IS NULL'));

        $run([new StatementRejected(StatementRejected::UNKNOWN_ACCOUNT, 'c.xml', 'three', 'S3')]);
        self::assertSame([StatementRejected::UNKNOWN_ACCOUNT], $this->connection->fetchFirstColumn('SELECT reason FROM import_errors'), 'the earlier run\'s rows are replaced');

        $run([]);
        self::assertSame(0, $this->rows('import_errors'), 'a rerun without rejections leaves none');
    }
}
