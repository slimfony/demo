<?php

declare(strict_types=1);

namespace Demo\Import;

use Demo\Imports\ImportMode;
use Demo\Imports\ImportSource;

/** What happened to one batch. */
final readonly class ImportResult
{
    /**
     * @param int                $rolledBack statements that were fine but were rolled back with their ZIP (strict mode only)
     * @param array<string, int> $reasons    how many statements ended with each reason code
     */
    public function __construct(
        public string $batchId,
        public ImportMode $mode,
        public ImportSource $source,
        public BatchStatus $status,
        public int $statementsOk,
        public int $statementsFailed,
        public int $rolledBack,
        public int $entries,
        public float $seconds,
        public array $reasons = [],
    ) {}
}
