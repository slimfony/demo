<?php

declare(strict_types=1);

namespace Demo\Camt;

/** Which way the money goes, as CAMT.053 writes it (`CdtDbtInd`) and the database stores it. */
enum Direction: string
{
    case Credit = 'CRDT';
    case Debit = 'DBIT';
}
