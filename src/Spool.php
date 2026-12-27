<?php

namespace Emargareten\NightwatchDatabase;

use Closure;
use RuntimeException;
use Throwable;

/**
 * An append-only file that app processes write to and the import command reads from.
 */
class Spool
{
    private const LOCK_TIMEOUT_MS = 250;

    public function __construct(
        private string $directory,
        private int $maxBytes,
    ) {
        //
    }

    /**
     * Append the records to the spool, one JSON document per line.
     *
     * @param  array<array<string, mixed>>  $records
     */
    public function append(array $records): void
    {
        if ($records === []) {
            return;
        }

        PrivateDirectory::ensureExists($this->directory);

        $lines = '';

        foreach ($records as $record) {
            try {
                // Encoding also resolves the lazy values Nightwatch puts in some records.
                $lines .= json_encode($record, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
            } catch (Throwable $e) {
                $this->recordFailure('Dropped a record. '.$e::class.': '.$e->getMessage());
            }
        }

        $this->withWriteLock(function () use ($lines) {
            $file = $this->open($this->currentPath(), 'ab');

            try {
                $size = fstat($file)['size'];

                if ($size === 0) {
                    @chmod($this->currentPath(), 0640);
                }

                if ($size + strlen($lines) > $this->maxBytes) {
                    throw new RuntimeException('The spool is full, records are being dropped. Is "nightwatch-database:import" scheduled and succeeding?');
                }

                if (@fwrite($file, $lines) !== strlen($lines)) {
                    // Don't leave half a line behind for the next writer to append to.
                    ftruncate($file, $size);

                    throw new RuntimeException('Unable to write to the spool. Is the disk full?');
                }
            } finally {
                fclose($file);
            }
        });
    }

    /**
     * Move the current spool aside, so it can be read without blocking writers. This
     * replaces the previous rotated file, so import and delete that one first.
     */
    public function rotate(): void
    {
        if (! is_file($this->currentPath())) {
            return;
        }

        $this->withWriteLock(function () {
            if (! rename($this->currentPath(), $this->rotatedPath())) {
                throw new RuntimeException('Unable to rotate the spool.');
            }
        });
    }

    public function rotatedPath(): string
    {
        return $this->directory.'/importing.ndjson';
    }

    /**
     * Run the callback unless another process is already importing.
     */
    public function whileImporting(Closure $callback): bool
    {
        PrivateDirectory::ensureExists($this->directory);

        $lock = $this->open($this->directory.'/import.lock', 'cb');

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }

            $callback();

            return true;
        } finally {
            fclose($lock);
        }
    }

    /**
     * Keep the latest failure in a single file, so a persistent failure can't flood the logs.
     */
    public function recordFailure(string $message): void
    {
        $message = '['.gmdate('Y-m-d H:i:s')."] {$message}\n";

        if (@file_put_contents($this->directory.'/last-error.log', $message) === false) {
            error_log('nightwatch-database: '.$message);
        }
    }

    private function currentPath(): string
    {
        return $this->directory.'/spool.ndjson';
    }

    private function withWriteLock(Closure $callback): void
    {
        $lock = $this->open($this->directory.'/spool.lock', 'cb');

        try {
            $deadline = hrtime(true) + self::LOCK_TIMEOUT_MS * 1_000_000;

            // The lock is only ever held for a single write or rename. Still, never
            // wait indefinitely, as this may run while a user waits for a response.
            while (! flock($lock, LOCK_EX | LOCK_NB)) {
                if (hrtime(true) > $deadline) {
                    throw new RuntimeException('Timed out waiting for the spool lock.');
                }

                usleep(500);
            }

            $callback();
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return resource
     */
    private function open(string $path, string $mode)
    {
        return @fopen($path, $mode) ?: throw new RuntimeException("Unable to open [{$path}]. Do all your PHP processes run as the same user?");
    }
}
