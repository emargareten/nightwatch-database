<?php

namespace Emargareten\NightwatchDatabase\Tests\Feature;

use Emargareten\NightwatchDatabase\Tests\TestCase;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Nightwatch\Events\IngestingEvents;
use Laravel\Nightwatch\Facades\Nightwatch;
use Orchestra\Testbench\Attributes\WithEnv;
use RuntimeException;

class CaptureTest extends TestCase
{
    use WithConsoleEvents;

    #[WithEnv('NIGHTWATCH_FORCE_REQUEST', '1')]
    public function test_a_request_ends_up_in_the_database_without_contacting_the_agent(): void
    {
        Route::get('/users/{id}', function () {
            DB::select('select 1 as one');

            return 'ok';
        });

        $this->get('/users/5')->assertOk();

        $this->assertStringContainsString('"t":"request"', $this->spooled());

        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $records = $this->records()->keyBy('type');
        $request = $records['request'];

        $this->assertSame('/users/{id}', $request->payload['route_path']);
        $this->assertSame(1, $request->payload['queries']);
        $this->assertSame($request->payload['duration'], $request->duration);
        $this->assertSame('select 1 as one', $records['query']->payload['sql']);

        // The query can be traced back to its request.
        $this->assertNotEmpty($request->trace_id);
        $this->assertSame($request->trace_id, $records['query']->trace_id);
        $this->assertSame($request->execution_id, $records['query']->execution_id);

        $this->assertEqualsWithDelta(time(), Carbon::parse($request->recorded_at, 'UTC')->timestamp, 60);
        $this->assertSame([], $this->nightwatchFailures);
    }

    #[WithEnv('NIGHTWATCH_FORCE_REQUEST', '1')]
    public function test_an_unhandled_exception_is_captured(): void
    {
        Route::get('/fail', fn () => throw new RuntimeException('Whoops!'));

        $this->get('/fail')->assertStatus(500);
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $exception = $this->records()->firstWhere('type', 'exception');

        $this->assertSame('Whoops!', $exception->payload['message']);
        $this->assertNotEmpty($exception->group_hash);
        $this->assertSame([], $this->nightwatchFailures);
    }

    public function test_lazy_values_of_a_job_attempt_are_resolved(): void
    {
        config(['queue.default' => 'database']);
        $this->createJobsTable();

        dispatch(new ExampleJob);
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        Nightwatch::digest();
        $this->artisan('nightwatch-database:import')->assertSuccessful();

        $attempt = $this->records()->firstWhere('type', 'job-attempt');

        $this->assertSame('processed', $attempt->payload['status']);
        $this->assertIsInt($attempt->payload['queries']);
        $this->assertSame($attempt->payload['attempt_id'], $attempt->execution_id);
        $this->assertSame([], $this->nightwatchFailures);
    }

    public function test_a_spool_that_can_not_be_written_never_breaks_the_app(): void
    {
        mkdir($this->directory);
        mkdir($this->directory.'/spool.ndjson');

        $this->assertFalse(event(new IngestingEvents([$this->record()]), halt: true));

        $this->assertStringContainsString('Unable to open', file_get_contents($this->directory.'/last-error.log'));
    }

    public function test_a_record_that_can_not_be_encoded_does_not_affect_the_others(): void
    {
        event(new IngestingEvents([
            $this->record(),
            $this->record(attributes: ['ttl' => INF]),
            $this->record(),
        ]), halt: true);

        $this->assertSame(2, substr_count($this->spooled(), "\n"));
        $this->assertStringContainsString('Dropped a record', file_get_contents($this->directory.'/last-error.log'));
    }

    public function test_records_are_dropped_once_the_spool_is_full(): void
    {
        config(['nightwatch-database.max_spool_megabytes' => 0.5]);

        $record = $this->record(attributes: ['sql' => str_repeat('x', 200_000)]);

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(event(new IngestingEvents([$record]), halt: true));
        }

        $this->assertSame(2, substr_count($this->spooled(), "\n"));
        $this->assertStringContainsString('The spool is full', file_get_contents($this->directory.'/last-error.log'));
    }

    public function test_successful_runs_of_its_own_commands_are_not_recorded(): void
    {
        event(new IngestingEvents([
            $this->record('command', ['name' => 'nightwatch-database:import', 'exit_code' => 0]),
            $this->record('command', ['name' => 'nightwatch-database:import', 'exit_code' => 1]),
            $this->record('command', ['name' => 'app:other', 'exit_code' => 0]),
            $this->record('scheduled-task', ['name' => 'php artisan nightwatch-database:import', 'status' => 'processed']),
            $this->record('scheduled-task', ['name' => 'php artisan nightwatch-database:import', 'status' => 'failed']),
            $this->record('scheduled-task', ['name' => 'php artisan app:other', 'status' => 'processed']),
        ]), halt: true);

        $this->assertSame(4, substr_count($this->spooled(), "\n"));
    }

    private function createJobsTable(): void
    {
        DB::getSchemaBuilder()->create('jobs', function ($table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
}

class ExampleJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        DB::select('select 1');
    }
}
