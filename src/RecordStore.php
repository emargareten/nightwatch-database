<?php

namespace Emargareten\NightwatchDatabase;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Throwable;

class RecordStore
{
    private const DATE_FORMAT = 'Y-m-d H:i:s.u';

    // Every row binds 7 values, and some SQLite versions allow only 999 per statement.
    private const CHUNK_ROWS = 100;

    private const CHUNK_BYTES = 1024 * 1024;

    public function __construct(
        private Connection $connection,
        private string $table,
    ) {
        //
    }

    public function ensureTableExists(): void
    {
        try {
            $this->connection->getPdo();
        } catch (SQLiteDatabaseDoesNotExistException $e) {
            PrivateDirectory::ensureExists(dirname($e->path));
            touch($e->path);
            @chmod($e->path, 0640);
        }

        $schema = $this->connection->getSchemaBuilder();

        if ($schema->hasTable($this->table)) {
            return;
        }

        $schema->create($this->table, function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('trace_id', 64)->nullable()->index();
            $table->string('execution_id', 64)->nullable();
            $table->string('group_hash', 32)->nullable();
            $table->unsignedBigInteger('duration')->nullable()->comment('microseconds');
            $table->dateTime('recorded_at', 6)->comment('UTC');
            $table->longText('payload');

            $table->index(['type', 'recorded_at']);
        });
    }

    /**
     * Import a file of JSON lines, all or nothing. Only malformed records and rows
     * the database will never accept are skipped, so they can't block the rest.
     *
     * @return array{imported: int, skipped: int, reason: string|null}
     */
    public function import(string $path): array
    {
        // The app may log its queries, and these contain the records.
        $events = $this->connection->getEventDispatcher();
        $this->connection->unsetEventDispatcher();

        try {
            return $this->importInTransaction($path);
        } finally {
            if ($events) {
                $this->connection->setEventDispatcher($events);
            }
        }
    }

    /**
     * @return array{imported: int, skipped: int, reason: string|null}
     */
    private function importInTransaction(string $path, bool $skipRejected = false): array
    {
        try {
            return $this->connection->transaction(fn () => $this->importLines($path, $skipRejected));
        } catch (PDOException $e) {
            // Looking for rejected rows is slower, so only do it when there are any.
            if (! $skipRejected && $this->isCausedByRow($e)) {
                return $this->importInTransaction($path, skipRejected: true);
            }

            // The message of a query exception contains the records we tried to insert,
            // which don't belong in the logs. So don't pass on the original either.
            throw new RuntimeException('Unable to import ['.basename($path).']: '.$this->reason($e));
        }
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return $this->query()->distinct()->pluck('type')->all();
    }

    /**
     * Delete in small chunks, so other writers never have to wait long.
     */
    public function prune(string $type, int|float $days): int
    {
        $before = now('UTC')->subSeconds((int) round($days * 86400))->format(self::DATE_FORMAT);
        $total = 0;

        do {
            // Deleting by date would lock that range in MySQL, and cause a deadlock
            // with an import that is running.
            $ids = $this->query()
                ->useWritePdo()
                ->where('type', $type)
                ->where('recorded_at', '<', $before)
                ->limit(1000)
                ->pluck('id');

            $total += $this->query()->whereIntegerInRaw('id', $ids)->delete();
        } while ($ids->isNotEmpty());

        return $total;
    }

    /**
     * @return array{imported: int, skipped: int, reason: string|null}
     */
    private function importLines(string $path, bool $skipRejected): array
    {
        $file = fopen($path, 'rb') ?: throw new RuntimeException("Unable to open [{$path}].");
        $maxBytes = $this->maxRecordBytes();
        $total = $bytes = 0;
        $rows = $rejected = [];

        while (($line = fgets($file)) !== false) {
            $total++;
            $size = strlen($line);

            if ($size > $maxBytes) {
                $rejected[] = 'Too large for the max_allowed_packet of the database';

                continue;
            }

            $row = $this->toRow(rtrim($line, "\n"));

            if ($row === null) {
                $rejected[] = 'Malformed record';

                continue;
            }

            if (count($rows) >= self::CHUNK_ROWS || $bytes + $size > min(self::CHUNK_BYTES, $maxBytes)) {
                array_push($rejected, ...$this->insert($rows, $skipRejected));
                $rows = [];
                $bytes = 0;
            }

            $rows[] = $row;
            $bytes += $size;
        }

        array_push($rejected, ...$this->insert($rows, $skipRejected));
        fclose($file);

        return [
            'imported' => $total - count($rejected),
            'skipped' => count($rejected),
            'reason' => $rejected[0] ?? null,
        ];
    }

    /**
     * MySQL closes the connection when a statement is too large, which looks like a
     * temporary failure. Only use half, as escaping can double the size of a record.
     */
    private function maxRecordBytes(): int
    {
        return in_array($this->connection->getDriverName(), ['mysql', 'mariadb'])
            ? intdiv((int) $this->connection->scalar('select @@max_allowed_packet'), 2)
            : PHP_INT_MAX;
    }

    /**
     * To skip rejected rows, keep halving until only those are left out.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string> Why rows were rejected
     */
    private function insert(array $rows, bool $skipRejected): array
    {
        if (! $skipRejected) {
            $this->query()->insert($rows);

            return [];
        }

        try {
            // A nested transaction, as some databases abort the outer one on any error.
            $this->connection->transaction(function () use ($rows) {
                try {
                    $this->query()->insert($rows);
                } catch (PDOException $e) {
                    // Laravel must see the actual error to roll back properly.
                    throw $this->rootCause($e);
                }
            });

            return [];
        } catch (PDOException $e) {
            if (! $this->isCausedByRow($e)) {
                throw $e;
            }

            if (count($rows) === 1) {
                return [$this->reason($e)];
            }
        }

        [$first, $second] = array_chunk($rows, (int) ceil(count($rows) / 2));

        return [...$this->insert($first, true), ...$this->insert($second, true)];
    }

    /**
     * Invalid values (SQLSTATE 22) and violated constraints (23) fail on every attempt,
     * unlike for example a full disk or a lost connection. MySQL reports text that
     * doesn't fit the character set as a general error (1366) instead.
     */
    private function isCausedByRow(PDOException $e): bool
    {
        $cause = $this->rootCause($e);

        return Str::startsWith((string) $cause->getCode(), ['22', '23'])
            || ($cause instanceof PDOException && ($cause->errorInfo[1] ?? null) === 1366);
    }

    private function reason(PDOException $e): string
    {
        // Some databases describe the failing row on the lines after the first.
        return Str::limit(Str::before($this->rootCause($e)->getMessage(), "\n"), 300);
    }

    /**
     * The error as reported by the database. Laravel wraps it in exceptions that
     * contain the inserted records, and that can be mistaken for a lock error if a
     * record happens to mention one.
     */
    private function rootCause(Throwable $e): Throwable
    {
        while ($e->getPrevious()) {
            $e = $e->getPrevious();
        }

        return $e;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function toRow(string $line): ?array
    {
        $record = json_decode($line, true);

        if (! is_array($record) || ! is_string($record['t'] ?? null) || ! is_numeric($record['timestamp'] ?? null)) {
            return null;
        }

        $text = fn (mixed $value): ?string => $value;

        try {
            return [
                'type' => $record['t'],
                'trace_id' => $text($record['trace_id'] ?? null),
                // Requests, commands and scheduled tasks start a trace, so their own id is the trace id.
                'execution_id' => $text($record['execution_id'] ?? $record['attempt_id'] ?? $record['trace_id'] ?? null),
                'group_hash' => $text($record['_group'] ?? null),
                // Negative when the system clock was adjusted in the meantime.
                'duration' => isset($record['duration']) ? max(0, (int) $record['duration']) : null,
                'recorded_at' => CarbonImmutable::createFromTimestampUTC((float) $record['timestamp'])->format(self::DATE_FORMAT),
                'payload' => $line,
            ];
        } catch (Throwable) {
            // An array instead of text, or a timestamp that isn't a real date.
            return null;
        }
    }

    private function query(): Builder
    {
        return $this->connection->table($this->table);
    }
}
