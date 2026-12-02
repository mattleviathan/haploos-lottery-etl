<?php

namespace App\Piermont;

use App\Models\OutboundFile;
use App\Piermont\Files\AccountsFile;
use App\Piermont\Files\EventFile;
use App\Piermont\Files\PersonsFile;
use App\Piermont\Files\TransactionsFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the day's files for Piermont and delivers them.
 *
 * Each file holds only the records that are new or have changed since they
 * were last delivered. A record counts as delivered only once its file has
 * been uploaded, so a failed run is simply repeated. Files are sent in the
 * order Alloy must load them: persons, then accounts, then transactions.
 * A file with nothing to report is still sent, with just its header, because
 * Alloy waits for every file in the manifest.
 */
class Exporter
{
    /**
     * @param  bool  $write  Keep a copy in the archive and record it in outbound_files.
     * @param  bool  $upload  Deliver to Piermont and mark the records as sent. Implies $write.
     * @return list<array{type: string, filename: string, skipped: bool, total: int, created: int, updated: int, warnings: array<string, int>}>
     */
    public function run(Carbon $date, bool $write = true, bool $upload = true): array
    {
        $customers = new Customers;
        $summaries = [];

        foreach ([new PersonsFile($customers), new AccountsFile($customers), new TransactionsFile($customers)] as $file) {
            $summaries[] = $this->export($file, $date, $write || $upload, $upload);
        }

        return $summaries;
    }

    private function export(EventFile $file, Carbon $date, bool $write, bool $upload): array
    {
        $type = $file->type();
        $filename = sprintf('%s_%s.csv', config("piermont.prefixes.{$type}"), $date->toDateString());
        $summary = ['type' => $type, 'filename' => $filename, 'skipped' => false, 'total' => 0, 'created' => 0, 'updated' => 0, 'warnings' => []];

        // Alloy has already ingested a delivered file; never replace it.
        if (OutboundFile::where('filename', $filename)->whereNotNull('sent_at')->exists()) {
            return ['skipped' => true] + $summary;
        }

        $records = $file->records();
        $sent = DB::table('outbound_records')->where('file_type', $type)->pluck('content_hash', 'external_id');
        [$createdEvent, $updatedEvent] = $file->eventTypes();
        $columns = $file->columns();
        $hashes = [];

        $csv = fopen('php://temp', 'w+');
        fputcsv($csv, $columns, ',', '"', '');

        foreach ($records as $id => $record) {
            $hash = hash('sha256', json_encode(array_diff_key($record, ['timestamp' => true])));

            if (($sent[$id] ?? null) === $hash) {
                continue;
            }

            $summary[isset($sent[$id]) ? 'updated' : 'created']++;
            $hashes[$id] = $hash;
            $record['event_type'] = isset($sent[$id]) ? $updatedEvent : $createdEvent;

            fputcsv($csv, array_map(fn ($column) => $record[$column] ?? '', $columns), ',', '"', '');
        }

        $summary['total'] = count($records);
        $summary['warnings'] = $file->warnings;

        if (! $write) {
            fclose($csv);

            return $summary;
        }

        rewind($csv);
        $contents = stream_get_contents($csv);
        fclose($csv);

        $archivedPath = sprintf('outbound/%s/%s', $date->format('Y/m'), $filename);
        Storage::disk(config('piermont.archive_disk'))->put($archivedPath, $contents);

        $ledger = OutboundFile::updateOrCreate(['filename' => $filename], [
            'file_type' => $type,
            'business_date' => $date->toDateString(),
            'sha256' => hash('sha256', $contents),
            'size_bytes' => strlen($contents),
            'rows_total' => count($hashes),
            'archived_path' => $archivedPath,
            'sent_at' => null,
        ]);

        if (! $upload) {
            return $summary;
        }

        Storage::disk(config('piermont.disk'))->put($filename, $contents);

        DB::transaction(function () use ($ledger, $type, $hashes) {
            $now = now();

            foreach (array_chunk($hashes, 500, preserve_keys: true) as $chunk) {
                DB::table('outbound_records')->upsert(
                    array_map(fn ($id, $hash) => [
                        'file_type' => $type,
                        'external_id' => (string) $id,
                        'content_hash' => $hash,
                        'outbound_file_id' => $ledger->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], array_keys($chunk), $chunk),
                    ['file_type', 'external_id'],
                    ['content_hash', 'outbound_file_id', 'updated_at'],
                );
            }

            $ledger->update(['sent_at' => $now]);
        });

        return $summary;
    }
}
