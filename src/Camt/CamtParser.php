<?php

declare(strict_types=1);

namespace Demo\Camt;

/**
 * Reads one CAMT.053 file: bounded in size, no DOCTYPE (so no entities and nothing is fetched from anywhere),
 * checked against the XSD, and only then read. Whatever is wrong ends as a StatementRejected with the line of the error.
 */
final readonly class CamtParser
{
    // (not NAMESPACE: PHP 8.6 deprecates a class constant of that name)
    private const string CAMT_NAMESPACE = 'urn:iso:std:iso:20022:tech:xsd:camt.053.001.02';
    private const int MAX_BYTES = 262_144;

    /**
     * @param non-empty-string $schemaPath
     */
    public function __construct(private string $schemaPath) {}

    /**
     * @throws StatementRejected
     */
    #[\NoDiscard]
    public function parse(string $xml, string $file): Statement
    {
        if ('' === $xml) {
            throw new StatementRejected(StatementRejected::SCHEMA_INVALID, $file, 'The file is empty.');
        }
        if (\strlen($xml) > self::MAX_BYTES) {
            throw new StatementRejected(StatementRejected::TOO_LARGE, $file, \sprintf('The file is larger than %d bytes.', self::MAX_BYTES));
        }
        if (false !== stripos($xml, '<!DOCTYPE') || false !== stripos($xml, '<!ENTITY')) {
            throw new StatementRejected(StatementRejected::UNSAFE_DOCUMENT, $file, 'A document type declaration is not accepted.');
        }

        $dom = $this->load($xml, $file);
        try {
            return $this->read($dom, $file);
        } catch (\UnexpectedValueException|\InvalidArgumentException $e) { // what the reduced schema lets through but the reading cannot use: an optional element that is needed, an amount of another shape
            throw new StatementRejected(StatementRejected::SCHEMA_INVALID, $file, mb_substr($e->getMessage(), 0, 200));
        }
    }

    private function read(\DOMDocument $dom, string $file): Statement
    {
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('c', self::CAMT_NAMESPACE);

        $opening = null;
        $closing = null;
        foreach ($this->elements($xpath, '/c:Document/c:BkToCstmrStmt/c:Stmt/c:Bal') as $balance) {
            $cents = Money::cents($this->text($xpath, 'c:Amt', $balance)) * (Direction::Debit === $this->direction($xpath, $balance) ? -1 : 1);
            if ('OPBD' === $this->text($xpath, 'c:Tp/c:CdOrPrtry/c:Cd', $balance)) {
                $opening = $cents;
            } else {
                $closing = $cents;
            }
        }

        $entries = [];
        foreach ($this->elements($xpath, '/c:Document/c:BkToCstmrStmt/c:Stmt/c:Ntry') as $entry) {
            $direction = $this->direction($xpath, $entry);
            $party = Direction::Debit === $direction ? 'CdtrAcct' : 'DbtrAcct'; // the other side of the payment
            $entries[] = new Entry(
                $this->text($xpath, 'c:NtryRef', $entry),
                Money::cents($this->text($xpath, 'c:Amt', $entry)),
                $direction,
                $this->text($xpath, 'c:BookgDt/c:Dt', $entry),
                $this->optional($xpath, "c:NtryDtls/c:TxDtls/c:RltdPties/c:$party/c:Id/c:IBAN", $entry),
                $this->optional($xpath, 'c:NtryDtls/c:TxDtls/c:RmtInf/c:Ustrd', $entry),
            );
        }

        $statement = '/c:Document/c:BkToCstmrStmt/c:Stmt/';

        return new Statement(
            $file,
            $this->text($xpath, $statement . 'c:Id'),
            $this->text($xpath, $statement . 'c:Acct/c:Id/c:IBAN'),
            $this->text($xpath, $statement . 'c:Acct/c:Ccy'),
            $this->text($xpath, $statement . 'c:FrToDt/c:FrDtTm'),
            $this->text($xpath, $statement . 'c:FrToDt/c:ToDtTm'),
            $opening ?? 0, // the schema demands both balances
            $closing ?? 0,
            $entries,
        );
    }

    /**
     * @param non-empty-string $xml
     */
    private function load(string $xml, string $file): \DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument();
            // LIBXML_NONET: never touch the network. Entities are not substituted (no LIBXML_NOENT) and DOCTYPE was refused above.
            // the text check above cannot see a DOCTYPE in a UTF-16 document, the parsed document can
            if ($dom->loadXML($xml, \LIBXML_NONET) && null !== $dom->doctype) {
                throw new StatementRejected(StatementRejected::UNSAFE_DOCUMENT, $file, 'A document type declaration is not accepted.');
            }
            if (null === $dom->documentElement || !$dom->schemaValidate($this->schemaPath)) {
                $first = array_first(libxml_get_errors());
                throw new StatementRejected(
                    StatementRejected::SCHEMA_INVALID,
                    $file,
                    null === $first ? 'The file does not follow the schema.' : \sprintf('Line %d: %s', $first->line, trim($first->message)),
                );
            }

            return $dom;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function direction(\DOMXPath $xpath, \DOMElement $context): Direction
    {
        return Direction::tryFrom($this->text($xpath, 'c:CdtDbtInd', $context)) ?? throw new \UnexpectedValueException('The indicator is neither CRDT nor DBIT.'); // the schema allows nothing else
    }

    private function text(\DOMXPath $xpath, string $expression, ?\DOMElement $context = null): string
    {
        return $this->optional($xpath, $expression, $context) ?? throw new \UnexpectedValueException('A required element is missing: ' . $expression);
    }

    /**
     * @return list<\DOMElement>
     */
    private function elements(\DOMXPath $xpath, string $expression): array
    {
        $found = [];
        $nodes = $xpath->query($expression);
        foreach (false === $nodes ? [] : $nodes as $node) {
            if ($node instanceof \DOMElement) {
                $found[] = $node;
            }
        }

        return $found;
    }

    private function optional(\DOMXPath $xpath, string $expression, ?\DOMElement $context = null): ?string
    {
        $nodes = $xpath->query($expression, $context);
        $node = false === $nodes ? null : $nodes->item(0);

        return $node instanceof \DOMElement ? trim($node->textContent) : null;
    }
}
