<?php

declare(strict_types=1);

namespace Demo\Imports;

final readonly class ArchiveLimits
{
    public const int MAX_COMPRESSION_RATIO = 100;

    /** A file in a ZIP: a plain name, no path, ending in `.xml`. */
    public const string NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.xml$/';

    public function __construct(
        public int $maxBytes,
        public int $maxFiles,
        public int $maxUnpackedBytes,
    ) {}
}
