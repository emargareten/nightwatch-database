<?php

namespace Emargareten\NightwatchDatabase;

use Laravel\Nightwatch\Events\IngestingEvents;
use Throwable;

class SpoolRecords
{
    public function __construct(private Spool $spool)
    {
        //
    }

    /**
     * Returning false tells Nightwatch not to send the records to its agent. This must
     * never throw: Nightwatch would keep the records and retry on every new one.
     */
    public function handle(IngestingEvents $event): ?bool
    {
        if (! config('nightwatch-database.enabled')) {
            return null;
        }

        try {
            $this->spool->append(array_filter(
                $event->records,
                fn (array $record) => ! $this->isOwnSuccessfulRun($record),
            ));
        } catch (Throwable $e) {
            $this->spool->recordFailure($e::class.': '.$e->getMessage());
        }

        return false;
    }

    /**
     * The import runs every minute, don't let it fill the database with itself.
     *
     * @param  array<string, mixed>  $record
     */
    private function isOwnSuccessfulRun(array $record): bool
    {
        return match ($record['t'] ?? null) {
            'command' => str_starts_with($record['name'], 'nightwatch-database:') && $record['exit_code'] === 0,
            'scheduled-task' => str_contains($record['name'], 'artisan nightwatch-database:') && $record['status'] !== 'failed',
            default => false,
        };
    }
}
