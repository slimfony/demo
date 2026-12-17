<?php

declare(strict_types=1);

namespace Demo\Tests\Support;

/** For a test that needs the real APCu (the shared memory of the server process). */
trait RequiresApcu
{
    private function requireApcu(): void
    {
        if (!\extension_loaded('apcu') || !filter_var(\ini_get('apc.enabled'), \FILTER_VALIDATE_BOOLEAN) || !filter_var(\ini_get('apc.enable_cli'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('Needs APCu with apc.enable_cli=1 (CI always has it).');
        }
    }
}
