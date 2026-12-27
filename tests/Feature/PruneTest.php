<?php

namespace Emargareten\NightwatchDatabase\Tests\Feature;

use Emargareten\NightwatchDatabase\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

class PruneTest extends TestCase
{
    public function test_it_prunes_each_type_by_its_own_retention(): void
    {
        config(['nightwatch-database.retention_days' => ['default' => 7, 'query' => 2, 'exception' => null, 'log' => -1, 'cache-event' => 0.5]]);

        $daysAgo = fn (string $type, float $days) => $this->record($type, ['timestamp' => microtime(true) - $days * 86400]);

        $this->spool([
            ...array_fill(0, 2500, $daysAgo('query', 3)),
            $daysAgo('query', 1.9),
            $daysAgo('request', 8),
            $daysAgo('request', 6.9),
            $daysAgo('exception', 1000),
            $daysAgo('log', 1000),
            $daysAgo('cache-event', 0.6),
            $daysAgo('cache-event', 0.4),
        ]);
        $this->artisan('nightwatch-database:import');

        $this->artisan('nightwatch-database:prune')
            ->expectsOutputToContain('Pruned 2502 records')
            ->assertSuccessful();

        $this->assertSame(['query', 'request', 'exception', 'log', 'cache-event'], $this->records()->pluck('type')->all());
    }

    public function test_it_can_run_before_the_first_import(): void
    {
        $this->artisan('nightwatch-database:prune')->assertSuccessful();
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_it_can_run_during_an_import(): void
    {
        $this->spool([$this->record('mail', ['timestamp' => microtime(true) - 8 * 86400])]);
        $this->artisan('nightwatch-database:import');
        $this->store()->disconnect();

        if (pcntl_fork() === 0) {
            try {
                usleep(300_000);
                $this->artisan('nightwatch-database:prune')->run();
            } finally {
                // Skip PHPUnit's shutdown handlers in the child process.
                pcntl_exec('/bin/sh', ['-c', 'exit']);
            }
        }

        $import = fn (int $secondsAgo) => $this->store()->table('nightwatch_records')->insert([
            'type' => 'mail',
            'recorded_at' => now('UTC')->subSeconds($secondsAgo),
            'payload' => '{}',
        ]);

        // The second record belongs between the old one and the first, which is
        // what makes MySQL report a deadlock if pruning locks that range.
        $this->store()->transaction(function () use ($import) {
            $import(10);
            usleep(1_000_000);
            $import(20);
        });

        pcntl_wait($status);

        $this->assertCount(2, $this->records());
    }

    public function test_the_package_does_not_schedule_anything_itself(): void
    {
        $this->assertSame([], $this->app->make(Schedule::class)->events());
    }
}
