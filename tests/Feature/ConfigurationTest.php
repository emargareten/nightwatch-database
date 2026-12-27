<?php

namespace Emargareten\NightwatchDatabase\Tests\Feature;

use Emargareten\NightwatchDatabase\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Laravel\Nightwatch\Events\IngestingEvents;
use Orchestra\Testbench\Attributes\WithEnv;

class ConfigurationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), LaterProvider::class];
    }

    public function test_relative_paths_start_from_the_root_of_the_app(): void
    {
        $relative = 'storage/nightwatch-test-'.bin2hex(random_bytes(6));
        $workingDirectory = getcwd();

        config(['nightwatch-database.spool_path' => $relative]);

        try {
            // Web requests don't run from the root of the app.
            chdir(public_path());

            $this->spool([$this->record()]);

            $this->assertFileExists(base_path($relative.'/spool.ndjson'));
            $this->assertDirectoryDoesNotExist(public_path($relative));
        } finally {
            chdir($workingDirectory);
            (new Filesystem)->deleteDirectory(base_path($relative));
            (new Filesystem)->deleteDirectory(public_path($relative));
        }
    }

    public function test_the_directory_is_kept_out_of_git_whichever_command_creates_it(): void
    {
        $this->artisan('nightwatch-database:prune')->assertSuccessful();
        $this->spool([$this->record()]);

        $this->assertStringEqualsFile($this->directory.'/.gitignore', "*\n");
    }

    public function test_other_users_can_not_read_the_files_in_an_existing_directory(): void
    {
        mkdir($this->directory, 0755);

        $this->spool([$this->record()]);
        $this->artisan('nightwatch-database:import')->assertSuccessful();
        $this->spool([$this->record()]);

        $files = [$this->directory.'/spool.ndjson', ...glob($this->directory.'/nightwatch.sqlite*')];

        foreach ($files as $file) {
            $this->assertSame('0640', substr(sprintf('%o', fileperms($file)), -4), $file);
        }

        $this->assertFileDoesNotExist($this->directory.'/.gitignore');
    }

    #[WithEnv('NIGHTWATCH_DATABASE_CONNECTION', '')]
    #[WithEnv('NIGHTWATCH_DATABASE_MAX_SPOOL_MB', '')]
    #[WithEnv('NIGHTWATCH_DATABASE_SPOOL_PATH', '')]
    #[WithEnv('NIGHTWATCH_DATABASE_SQLITE_PATH', '')]
    public function test_blank_settings_use_the_defaults(): void
    {
        if ($this->store()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The default is SQLite.');
        }

        $config = require __DIR__.'/../../config/nightwatch-database.php';

        $this->assertSame('nightwatch_database', $config['connection']);
        $this->assertSame(256, $config['max_spool_megabytes']);
        $this->assertSame(storage_path('nightwatch-database'), $config['spool_path']);
        $this->assertSame(storage_path('nightwatch-database/nightwatch.sqlite'), $config['sqlite_path']);

        $this->spool([$this->record()]);
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $this->assertCount(1, $this->records());
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('nightwatch_records'));
    }

    public function test_it_listens_before_other_providers_are_registered(): void
    {
        $this->assertTrue(LaterProvider::$wasListening);
    }

    public function test_records_are_left_to_the_agent_when_disabled(): void
    {
        config(['nightwatch-database.enabled' => false]);

        $this->assertNull(event(new IngestingEvents([$this->record()]), halt: true));
        $this->assertSame('', $this->spooled());
    }
}

class LaterProvider extends ServiceProvider
{
    public static bool $wasListening = false;

    public function register(): void
    {
        self::$wasListening = $this->app->make('events')->hasListeners(IngestingEvents::class);
    }
}
