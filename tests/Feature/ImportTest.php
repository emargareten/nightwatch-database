<?php

namespace Emargareten\NightwatchDatabase\Tests\Feature;

use Emargareten\NightwatchDatabase\Spool;
use Emargareten\NightwatchDatabase\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Nightwatch\Events\IngestingEvents;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use RuntimeException;

class ImportTest extends TestCase
{
    public function test_it_creates_the_database_and_works_with_an_empty_spool(): void
    {
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $this->assertCount(0, $this->records());

        if ($this->store()->getDriverName() === 'sqlite') {
            $this->assertSame('wal', $this->store()->selectOne('pragma journal_mode')->journal_mode);
        }
    }

    public function test_it_imports_in_order_and_removes_the_files(): void
    {
        foreach (range(1, 1200) as $i) {
            $this->spool([$this->record(attributes: ['i' => $i, 'sql' => "naïve \u{1F989} \0 \n"])]);
        }

        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $records = $this->records();

        $this->assertSame(range(1, 1200), $records->pluck('payload.i')->all());
        $this->assertSame("naïve \u{1F989} \0 \n", $records[0]->payload['sql']);
        $this->assertFileDoesNotExist($this->directory.'/importing.ndjson');
        $this->assertFileDoesNotExist($this->directory.'/spool.ndjson');
    }

    public function test_malformed_records_are_skipped(): void
    {
        $this->spool([$this->record()]);
        file_put_contents($this->directory.'/spool.ndjson', "{\"t\":\"que\n[]\n\n", FILE_APPEND);
        $this->spool([
            $this->record(attributes: ['timestamp' => 1e18]),
            $this->record(attributes: ['trace_id' => ['a']]),
            $this->record(attributes: ['_group' => ['a' => 1]]),
        ]);

        $this->artisan('nightwatch-database:import')
            ->expectsOutputToContain('Skipped 6')
            ->assertSuccessful();

        $this->assertCount(1, $this->records());
    }

    public function test_a_failed_import_is_retried_without_losing_or_duplicating_records(): void
    {
        $this->artisan('nightwatch-database:import');
        $this->spool(array_map(
            fn (int $i) => $this->record(attributes: ['i' => $i, 'headers' => 'SECRET']),
            range(1, 700),
        ));

        $this->failInserts(when: "new.payload like '%\"i\":650,%'", mentioning: 'halfway');
        $this->assertImportFailsWithoutLeakingRecords('halfway');

        $this->assertCount(0, $this->records());
        $this->assertFileExists($this->directory.'/importing.ndjson');

        $this->stopFailingInserts();
        $this->spool([$this->record()]);
        $this->artisan('nightwatch-database:import');

        $this->assertCount(701, $this->records());
    }

    public function test_a_lock_error_does_not_leak_records(): void
    {
        $this->artisan('nightwatch-database:import');
        $this->failInserts(when: '1 = 1', mentioning: 'database is locked');
        $this->spool([$this->record(attributes: ['headers' => 'SECRET'])]);

        $this->assertImportFailsWithoutLeakingRecords('database is locked');
    }

    public function test_rows_the_database_rejects_do_not_block_the_others(): void
    {
        $this->spool([$this->record(attributes: ['i' => 0, 'execution_id' => 'taken'])]);
        $this->artisan('nightwatch-database:import');
        $this->store()->getSchemaBuilder()->table('nightwatch_records', fn ($table) => $table->unique('execution_id'));

        // Laravel looks for lock errors in the full message, including the inserted values.
        $this->spool(array_map(
            fn (int $i) => $this->record(attributes: [
                'i' => $i,
                'execution_id' => in_array($i, [1, 120, 250]) ? 'taken' : null,
                'sql' => 'SECRET deadlock detected',
            ]),
            range(1, 250),
        ));

        $this->artisan('nightwatch-database:import')
            ->expectsOutputToContain('Skipped 3')
            ->assertSuccessful();

        $this->assertSame(array_values(array_diff(range(0, 250), [1, 120, 250])), $this->records()->pluck('payload.i')->all());
        $this->assertFileDoesNotExist($this->directory.'/importing.ndjson');

        $log = file_get_contents($this->directory.'/last-error.log');
        $this->assertStringContainsString('Skipped 3 records. SQLSTATE[23', $log);
        $this->assertStringNotContainsString('SECRET', $log);
    }

    public function test_text_mysql_can_not_store_does_not_block_the_others(): void
    {
        $this->artisan('nightwatch-database:import');
        $this->store()->beforeExecuting(function (string $query, array $bindings) {
            if (str_contains(implode($bindings), "\u{1F989}")) {
                $e = new PDOException('SQLSTATE[HY000]: General error: 1366 Incorrect string value');
                $e->errorInfo = ['HY000', 1366, 'Incorrect string value'];

                throw $e;
            }
        });

        $this->spool([$this->record(), $this->record(attributes: ['sql' => "\u{1F989}"]), $this->record()]);

        $this->artisan('nightwatch-database:import')
            ->expectsOutputToContain('Skipped 1')
            ->assertSuccessful();

        $this->assertCount(2, $this->records());
    }

    public function test_a_record_that_is_too_large_for_mysql_does_not_block_the_others(): void
    {
        if ($this->store()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only MySQL has this limit.');
        }

        $limit = $this->store()->scalar('select @@global.max_allowed_packet');
        $this->store()->unprepared('set global max_allowed_packet = 4194304');
        $this->store()->reconnect();

        try {
            $this->spool([
                $this->record(),
                $this->record(attributes: ['sql' => str_repeat('x', 5_000_000)]),
                $this->record(attributes: ['sql' => str_repeat('x', 1_500_000)]),
                $this->record(),
            ]);

            $this->artisan('nightwatch-database:import')
                ->expectsOutputToContain('Skipped 1')
                ->assertSuccessful();

            $this->assertCount(3, $this->records());
            $this->assertStringContainsString('max_allowed_packet', file_get_contents($this->directory.'/last-error.log'));
        } finally {
            $this->store()->reconnect();
            $this->store()->unprepared("set global max_allowed_packet = {$limit}");
        }
    }

    public function test_query_listeners_do_not_receive_the_records(): void
    {
        $queries = '';
        DB::listen(function ($query) use (&$queries) {
            $queries .= $query->sql.implode(' ', $query->bindings);
        });

        $this->spool([$this->record(attributes: ['headers' => 'SECRET'])]);
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $this->assertStringNotContainsString('SECRET', $queries);

        // They do receive the queries that follow.
        $this->assertCount(1, $this->records());
        $this->assertStringContainsString('order by', $queries);
    }

    public function test_negative_durations_are_stored_as_zero(): void
    {
        $this->spool([$this->record(attributes: ['duration' => -5]), $this->record()]);

        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $this->assertSame([0, null], $this->records()->pluck('duration')->all());
    }

    public function test_inserts_stay_below_the_parameter_limit_of_older_databases(): void
    {
        $bindings = [];
        $this->store()->beforeExecuting(function (string $query, array $values) use (&$bindings) {
            $bindings[] = count($values);
        });

        $this->spool(array_fill(0, 550, $this->record()));
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $this->assertCount(550, $this->records());
        $this->assertLessThanOrEqual(999, max($bindings));
    }

    public function test_the_directory_can_contain_pattern_characters(): void
    {
        config(['nightwatch-database.spool_path' => $this->directory.'/release[1]*']);

        $this->spool([$this->record()]);
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $this->assertCount(1, $this->records());
    }

    public function test_only_one_import_runs_at_a_time(): void
    {
        $spool = $this->app->make(Spool::class);

        $this->assertTrue($spool->whileImporting(function () use ($spool) {
            $this->assertFalse($spool->whileImporting(fn () => $this->fail()));
        }));
    }

    #[RequiresPhpExtension('pcntl')]
    public function test_no_records_are_lost_while_processes_write_during_imports(): void
    {
        $this->artisan('nightwatch-database:import');
        $this->store()->disconnect();

        foreach (range(1, 6) as $worker) {
            if (pcntl_fork() === 0) {
                foreach (range(1, 400) as $i) {
                    event(new IngestingEvents([$this->record(attributes: ['key' => "{$worker}-{$i}", 'pad' => str_repeat('x', 5000)])]), halt: true);
                }

                // Skip PHPUnit's shutdown handlers in the child process.
                pcntl_exec('/bin/sh', ['-c', 'exit']);
            }
        }

        do {
            $running = pcntl_waitpid(-1, $status, WNOHANG) !== -1;
            $this->artisan('nightwatch-database:import')->run();
        } while ($running);

        $keys = $this->records()->pluck('payload.key');

        $this->assertCount(2400, $keys);
        $this->assertCount(2400, $keys->unique());
    }

    private function assertImportFailsWithoutLeakingRecords(string $reason): void
    {
        try {
            $this->withoutMockingConsoleOutput()->artisan('nightwatch-database:import');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
            $this->assertStringNotContainsString('SECRET', (string) $e);
            $this->assertNull($e->getPrevious());

            $log = file_get_contents($this->directory.'/last-error.log');
            $this->assertStringContainsString($reason, $log);
            $this->assertStringNotContainsString('SECRET', $log);

            return;
        }

        $this->fail('The import should have failed.');
    }

    /**
     * Fail with an error that isn't caused by the row: a missing table with the given name.
     */
    private function failInserts(string $when, string $mentioning): void
    {
        $statement = 'insert into '.$this->store()->getQueryGrammar()->wrap($mentioning).' values (1);';
        $trigger = 'create trigger fail before insert on nightwatch_records';

        $this->store()->unprepared(match ($this->store()->getDriverName()) {
            'mysql' => "{$trigger} for each row begin if {$when} then {$statement} end if; end",
            'pgsql' => "create or replace function fail() returns trigger language plpgsql as
                'begin if ".str_replace("'", "''", $when)." then {$statement} end if; return new; end';
                {$trigger} for each row execute function fail()",
            default => "{$trigger} when {$when} begin {$statement} end",
        });
    }

    private function stopFailingInserts(): void
    {
        $this->store()->unprepared('drop trigger fail'.($this->store()->getDriverName() === 'pgsql' ? ' on nightwatch_records' : ''));
    }
}
