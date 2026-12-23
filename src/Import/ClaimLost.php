<?php

declare(strict_types=1);

namespace Demo\Import;

/** Another worker has taken the batch over (this one was too slow and counted as dead): whatever it still wanted to write is not written. */
final class ClaimLost extends \RuntimeException {}
