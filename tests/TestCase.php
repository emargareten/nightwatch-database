<?php

namespace Emargareten\NightwatchDatabase\Tests;

use Emargareten\NightwatchDatabase\NightwatchDatabaseServiceProvider;
use Emargareten\NightwatchDatabase\Spool;
use Illuminate\Database\Connection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Nightwatch\NightwatchServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Throwable;

abstract class TestCase extends Orchestra
{
    protected string $directory;

    /** @var list<Throwable> */
    protected array $nightwatchFailures = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/nightwatch-database-'.bin2hex(random_bytes(6));

        parent::setUp();

        // No agent is running, so any attempt to contact it ends up here.
        Nightwatch::handleUnrecoverableExceptionsUsing(function (Throwable $e) {
            $this->nightwatchFailures[] = $e;
        });

        if ($this->store()->getDriverName() !== 'sqlite') {
            Nightwatch::ignore(fn () => $this->store()->getSchemaBuilder()->dropIfExists('nightwatch_records'));
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        NightwatchServiceProvider::flushState();
        (new Filesystem)->deleteDirectory($this->directory);
    }

    protected function getPackageProviders($app): array
    {
        return [NightwatchServiceProvider::class, NightwatchDatabaseServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('nightwatch-database.spool_path', $this->directory);
        $app['config']->set('nightwatch-database.sqlite_path', $this->directory.'/nightwatch.sqlite');
    }

    protected function store(): Connection
    {
        return DB::connection(config('nightwatch-database.connection'));
    }

    /**
     * The imported records, with their payload decoded.
     */
    protected function records(): Collection
    {
        return Nightwatch::ignore(fn () => $this->store()->table('nightwatch_records')->orderBy('id')->get())
            ->each(function ($row) {
                $row->payload = json_decode($row->payload, true);
            });
    }

    protected function spool(array $records): void
    {
        $this->app->make(Spool::class)->append($records);
    }

    protected function spooled(): string
    {
        return (string) @file_get_contents($this->directory.'/spool.ndjson');
    }

    protected function record(string $type = 'query', array $attributes = []): array
    {
        return ['v' => 1, 't' => $type, 'timestamp' => microtime(true), ...$attributes];
    }
}
