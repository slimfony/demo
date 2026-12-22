<?php

declare(strict_types=1);

namespace Demo\Chaos;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * "Kill an importer" is a token in a table: the next importer that takes a batch finds it, removes it and dies.
 * Exactly one importer dies per token, however many look for it at once (`FOR UPDATE SKIP LOCKED`).
 */
final readonly class KillTokens
{
    /** The most tokens that wait at once: the endpoint is open to every visitor, and a token waits until an importer takes a batch. */
    public const int MAX_PENDING = 8;

    public function __construct(private Connection $connection) {}

    /** False when too many tokens wait already (nothing was added). The count and the insert are one statement. */
    #[\NoDiscard]
    public function add(): bool
    {
        return 1 === $this->connection->executeStatement(
            "INSERT INTO chaos (action) SELECT 'kill_importer' WHERE (SELECT count(*) FROM chaos WHERE action = 'kill_importer') < ?",
            [self::MAX_PENDING],
            [ParameterType::INTEGER],
        );
    }

    /** True when this caller got a token, and so is the one that has to die. */
    #[\NoDiscard]
    public function take(): bool
    {
        return false !== $this->connection->fetchOne(
            "DELETE FROM chaos WHERE id = (SELECT id FROM chaos WHERE action = 'kill_importer' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED) RETURNING id",
        );
    }
}
