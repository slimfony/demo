<?php

declare(strict_types=1);

namespace Demo\Imports;

/** Makes the ids of batches and runs: random (version 4) UUIDs. */
final class UuidGenerator
{
    public function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

        return $bytes |> bin2hex(...) |> str_split(?, 4) |> vsprintf('%s%s-%s-%s-%s-%s%s%s', ?);
    }
}
