<?php

declare(strict_types=1);

namespace Demo\Import;

/** Where a batch stands, as the `batches.status` column stores it. An import ends a batch as `Done` or `Failed`. */
enum BatchStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
