<?php

namespace App\Piermont\Files;

use Illuminate\Support\Carbon;

/**
 * One of the CSV files Alloy ingests. Subclasses list the columns in the
 * order of Alloy's sample files and build every record that could be sent;
 * the exporter decides which of them are new or changed.
 */
abstract class EventFile
{
    /** @var array<string, int> Problems worth reporting, as message => number of records. Never contains record contents. */
    public array $warnings = [];

    /** Key into config('piermont.prefixes'); also the file_type in the ledger. */
    abstract public function type(): string;

    /** @return list<string> */
    abstract public function columns(): array;

    /** event_type for a record sent for the first time, and for one sent again. */
    abstract public function eventTypes(): array;

    /**
     * Every current record, keyed by its external id. Columns left out are
     * sent empty. event_type is filled in by the exporter.
     *
     * @return array<string, array<string, string|int|null>>
     */
    abstract public function records(): array;

    protected function warn(string $message): void
    {
        $this->warnings[$message] = ($this->warnings[$message] ?? 0) + 1;
    }

    /** A datetime as Ericsson sent it, converted to ISO 8601 UTC. */
    protected function ericssonTime(string $value): string
    {
        return $this->iso(Carbon::parse($value, config('piermont.ericsson_timezone')));
    }

    protected function iso(Carbon $time): string
    {
        return $time->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** A decimal amount as a whole number of cents, without float rounding. */
    protected function cents(string $amount): int
    {
        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = explode('.', ltrim($amount, '-').'.');
        $cents = (int) $whole * 100 + (int) round((int) str_pad(substr($fraction, 0, 4), 4, '0') / 100);

        return $negative ? -$cents : $cents;
    }
}
