<?php

namespace Emargareten\NightwatchDatabase;

use Illuminate\Support\ServiceProvider;
use Laravel\Nightwatch\Events\IngestingEvents;

class NightwatchDatabaseServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/nightwatch-database.php', 'nightwatch-database');

        $this->app->singleton(Spool::class, fn () => new Spool(
            directory: $this->absolutePath(config('nightwatch-database.spool_path')),
            maxBytes: (int) ((float) config('nightwatch-database.max_spool_megabytes') * 1024 * 1024),
        ));

        $this->app->singleton(RecordStore::class, fn ($app) => new RecordStore(
            connection: $app->make('db')->connection(config('nightwatch-database.connection')),
            table: config('nightwatch-database.table'),
        ));

        // Listen as early as possible, so exceptions thrown while other providers
        // are still being registered are captured too.
        $this->app->make('events')->listen(IngestingEvents::class, SpoolRecords::class);
    }

    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        config()->set('database.connections.nightwatch_database', [
            'driver' => 'sqlite',
            'database' => $this->absolutePath(config('nightwatch-database.sqlite_path')),
            'prefix' => '',
            'busy_timeout' => 60000,
            'journal_mode' => 'wal',
            'synchronous' => 'normal',
        ]);

        if ($this->app->runningInConsole()) {
            $this->commands([
                Commands\ImportCommand::class,
                Commands\PruneCommand::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/nightwatch-database.php' => config_path('nightwatch-database.php'),
            ], 'nightwatch-database-config');
        }
    }

    /**
     * Web requests run from the public directory, so a relative path would end up
     * there and make the records downloadable.
     */
    private function absolutePath(string $path): string
    {
        $isAbsolute = preg_match('#^([/\\\\]|[a-z]:[/\\\\])#i', $path) === 1;

        return $isAbsolute ? $path : $this->app->basePath($path);
    }
}
