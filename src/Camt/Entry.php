<?php

declare(strict_types=1);

namespace Demo\Camt;

final readonly class Entry
{
    public function __construct(
        public string $reference,
        public int $cents,
        public Direction $direction,
        public string $bookingDate,
        public ?string $counterparty,
        public ?string $remittance,
    ) {}

    /** Positive for money in, negative for money out. */
    public function signedCents(): int
    {
        return Direction::Credit === $this->direction ? $this->cents : -$this->cents;
    }
}
