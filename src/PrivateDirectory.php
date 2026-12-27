<?php

namespace Emargareten\NightwatchDatabase;

use RuntimeException;

class PrivateDirectory
{
    /**
     * Create the directory, closed to other users and ignored by git. A directory that
     * already exists is left alone, as it may contain other files.
     */
    public static function ensureExists(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (! @mkdir($path, 0750, true) && ! is_dir($path)) {
            throw new RuntimeException("Unable to create the directory [{$path}].");
        }

        @file_put_contents($path.'/.gitignore', "*\n");
    }
}
