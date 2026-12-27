# Nightwatch Database

Store [Laravel Nightwatch](https://github.com/laravel/nightwatch) data in your own database, SQLite by default. No agent process, no account and no dashboard: just a table you can query.

```
request / job / command ──▶ spool file ──(import, every minute)──▶ SQLite
```

Nightwatch does the capturing, sampling, filtering and redacting. This package takes each batch of records just before it would be sent to the Nightwatch agent, appends it to a file, and tells Nightwatch not to send it. Your app never waits for the database.

## Requirements

- PHP 8.2+, Laravel 12+, Nightwatch 1.29+
- A persistent local disk (so not Vapor, or containers that lose their files)

## Installation

```bash
composer require emargareten/nightwatch-database
```

Schedule both commands in `routes/console.php`. **The package does not schedule anything itself, and nothing reaches the database until the import runs.**

```php
Schedule::command('nightwatch-database:import')->everyMinute()->runInBackground();
Schedule::command('nightwatch-database:prune')->daily();
```

To record your logs too, add the `nightwatch` channel to your log stack in `.env`, next to the channels you already use:

```
LOG_CHANNEL=stack
LOG_STACK=single,nightwatch
```

That's all. The database and table are created by the first import. You don't need a `NIGHTWATCH_TOKEN`, and should not run `nightwatch:agent`.

Before deploying, check that:

- **Web, queue and scheduler processes run as the same user**, otherwise they can't write to each other's files.
- **`storage` is shared between releases** if you use zero-downtime deployments.
- **Nightwatch is off in your tests**: set `NIGHTWATCH_ENABLED=false` in `phpunit.xml`.

## Configuration

You can set these in `.env`:

| Setting | Default | |
|---|---|---|
| `NIGHTWATCH_DATABASE_ENABLED` | `true` | Set to `false` to let Nightwatch send its data to the regular agent again |
| `NIGHTWATCH_DATABASE_CONNECTION` | Its own SQLite database | The connection to store the records in |
| `NIGHTWATCH_DATABASE_SQLITE_PATH` | `storage/nightwatch-database/nightwatch.sqlite` | Where the SQLite database is |
| `NIGHTWATCH_DATABASE_SPOOL_PATH` | `storage/nightwatch-database` | Where records wait until they are imported |
| `NIGHTWATCH_DATABASE_MAX_SPOOL_MB` | `256` | How large the spool can get before new records are dropped |

Paths can be absolute or relative to the root of your app. Don't point them at a public directory. Folders the package creates are closed to other users and ignored by git. If you use a folder that already exists, take care of both yourself.

The package is tested on SQLite, MySQL and Postgres. In MySQL, use a `utf8mb4` connection so no records are skipped. Records larger than half of its `max_allowed_packet` are always skipped, which with the default of 64 MB shouldn't happen.

To change how long records are kept, publish the config file:

```bash
php artisan vendor:publish --tag=nightwatch-database-config
```

Retention is set per record type, in days. Use `null` to keep a type forever, or a decimal such as `0.5` for 12 hours:

```php
'retention_days' => [
    'default' => 7,
    'exception' => 30,
    'query' => 2,
    'cache-event' => 2,
],
```

Sampling and filtering are configured in Nightwatch itself, for example `NIGHTWATCH_REQUEST_SAMPLE_RATE=0.1` or `NIGHTWATCH_IGNORE_CACHE_EVENTS=true`.

## How often to import

Every minute is a good default. A run takes a fraction of a second, mostly to start Laravel, and it runs in the background. If the previous import is still running, the new one exits and the records wait for the next run.

A longer interval means older data, and less room before the 256 MB spool is full and new records are dropped. As a rough guide, for requests that create 36 records (about 25 KB) each:

| Import runs every | Steady traffic that fills the spool |
|---|---|
| 1 minute | about 170 requests per second |
| 5 minutes | about 35 requests per second |
| 1 hour | about 3 requests per second |

`everyFiveMinutes()` is fine for low traffic. Longer than that is not recommended.

## Querying

Everything is in the `nightwatch_records` table, by default in `storage/nightwatch-database/nightwatch.sqlite`:

| Column | |
|---|---|
| `type` | `request`, `query`, `exception`, `job-attempt`, `queued-job`, `command`, `scheduled-task`, `cache-event`, `outgoing-request`, `mail`, `notification`, `log`, `user` |
| `trace_id` | Shared by everything that started from the same request, including its queued jobs |
| `execution_id` | The single request, job attempt or command the record belongs to |
| `group_hash` | The same for similar records, e.g. one route or one SQL statement |
| `duration` | Microseconds |
| `recorded_at` | UTC |
| `payload` | The full record as JSON |

```sql
-- Slowest routes of the last day
select payload->>'route_path' as route, count(*) as hits, avg(duration) / 1000 as avg_ms, max(duration) / 1000 as max_ms
from nightwatch_records
where type = 'request' and recorded_at > datetime('now', '-1 day')
group by group_hash order by avg_ms desc limit 20;

-- Most frequent exceptions
select payload->>'class' as class, payload->>'message' as message, count(*) as total, max(recorded_at) as last_seen
from nightwatch_records
where type = 'exception'
group by group_hash order by total desc;

-- Everything that happened in one trace
select recorded_at, type, duration, payload from nightwatch_records where trace_id = '...' order by recorded_at;
```

These queries are for SQLite 3.38 or newer. In older versions, such as the one in Ubuntu 22.04, write `json_extract(payload, '$.route_path')` instead of `payload->>'route_path'`. In other databases, replace these parts:

| SQLite | MySQL | Postgres |
|---|---|---|
| `payload->>'route_path'` | `payload->>'$.route_path'` | `payload::json->>'route_path'` |
| `datetime('now', '-1 day')` | `utc_timestamp() - interval 1 day` | `now() at time zone 'utc' - interval '1 day'` |

In queries with `group by`, both also need the JSON fields wrapped in `any_value()`, for example `any_value(payload->>'$.route_path') as route`. Before Postgres 16, use `max()` instead.

## AI agents

The package includes a [Laravel Boost](https://laravel.com/docs/boost) skill that teaches AI agents to query the data. Run `php artisan boost:install` or `boost:update` to add it to your app. You can then ask your agent things like:

- Why is the app slow since yesterday?
- What causes this error, and which requests does it affect?
- Why do these jobs keep failing?
- Which pages run the same query many times?

Or schedule an agent to review the past day every night.

Give the agent a copy of the SQLite file or a read-only database user, not write access. Records contain personal data, which is sent to your AI provider when an agent reads them.

## Good to know

- **Failures never reach your app.** If records can't be written they are dropped, and the reason is kept in `storage/nightwatch-database/last-error.log`.
- **The spool is capped** at 256 MB. If the import stops running, new records are dropped instead of filling the disk. While imports are failing there can be two files of up to that size, so allow for 512 MB.
- **Failed imports are retried** on the next run, and the reason is noted in `last-error.log`. Only malformed records and ones the database will never accept are skipped, which is noted there too. If the process is killed at the exact moment between saving a file and deleting it, that file is imported twice.
- **Plan for about 1 KB per record.** A request with 30 queries is over 30 records, so sample or filter on busy apps.
- **SQLite files don't shrink after pruning**, but the freed space is reused.
- **Records can contain sensitive data**, such as URLs, log messages and headers. See `redact_headers` and the redaction callbacks in the Nightwatch docs.
- **Other `IngestingEvents` listeners** in your app must not return `true`. Laravel would stop there and this package would never see the records.

## Development

```bash
composer test     # PHPUnit
composer analyse  # PHPStan
composer format   # Pint, fixes the code style
```

The tests use SQLite. To run them on MySQL (`mysql`) or Postgres (`pgsql`), point them at an empty database, as they drop the `nightwatch_records` table:

```bash
NIGHTWATCH_DATABASE_CONNECTION=mysql DB_PORT=3306 DB_DATABASE=nightwatch_test DB_USERNAME=root DB_PASSWORD= composer test
```

## License

MIT, see [LICENSE.md](LICENSE.md).
