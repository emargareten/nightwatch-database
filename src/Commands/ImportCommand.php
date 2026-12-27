<?php

namespace Emargareten\NightwatchDatabase\Commands;

use Emargareten\NightwatchDatabase\RecordStore;
use Emargareten\NightwatchDatabase\Spool;
use Illuminate\Console\Command;
use Laravel\Nightwatch\Facades\Nightwatch;
use Throwable;

class ImportCommand extends Command
{
    protected $signature = 'nightwatch-database:import';

    protected $description = 'Import the spooled Nightwatch records into the database';

    private int $imported;

    private int $skipped;

    public function handle(Spool $spool, RecordStore $store): int
    {
        try {
            $ran = Nightwatch::ignore(fn () => $spool->whileImporting(function () use ($spool, $store) {
                $this->imported = $this->skipped = 0;

                $store->ensureTableExists();

                // First retry what an earlier run left behind. If that fails again we stop
                // here, so the size limit on the current spool keeps protecting the disk.
                $this->importRotatedFile($spool, $store);

                $spool->rotate();

                $this->importRotatedFile($spool, $store);
            }));
        } catch (Throwable $e) {
            $spool->recordFailure($e::class.': '.$e->getMessage());

            throw $e;
        }

        if (! $ran) {
            $this->components->info('Another import is already running.');

            return self::SUCCESS;
        }

        $this->components->info("Imported {$this->imported} records.");

        if ($this->skipped > 0) {
            $this->components->warn("Skipped {$this->skipped} records that can not be imported.");
        }

        return self::SUCCESS;
    }

    private function importRotatedFile(Spool $spool, RecordStore $store): void
    {
        $path = $spool->rotatedPath();

        if (! is_file($path)) {
            return;
        }

        $result = $store->import($path);
        unlink($path);

        $this->imported += $result['imported'];
        $this->skipped += $result['skipped'];

        if ($result['skipped'] > 0) {
            $spool->recordFailure("Skipped {$result['skipped']} records. {$result['reason']}");
        }
    }
}
