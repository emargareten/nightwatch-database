<?php

namespace Emargareten\NightwatchDatabase\Commands;

use Emargareten\NightwatchDatabase\RecordStore;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Laravel\Nightwatch\Facades\Nightwatch;

class PruneCommand extends Command
{
    protected $signature = 'nightwatch-database:prune';

    protected $description = 'Delete Nightwatch records that are older than their retention period';

    public function handle(RecordStore $store): int
    {
        $pruned = Nightwatch::ignore(function () use ($store) {
            $store->ensureTableExists();

            $retention = config('nightwatch-database.retention_days');
            $pruned = 0;

            foreach ($store->types() as $type) {
                $days = Arr::get($retention, $type, $retention['default'] ?? null);

                // Null keeps records forever. So does -1, which would otherwise delete everything.
                if ($days !== null && $days >= 0) {
                    $pruned += $store->prune($type, $days);
                }
            }

            return $pruned;
        });

        $this->components->info("Pruned {$pruned} records.");

        return self::SUCCESS;
    }
}
