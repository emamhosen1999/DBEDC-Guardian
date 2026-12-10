<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class PruneExpiredFileCache extends Command
{
    protected $signature = 'cache:prune-expired
                            {--dry-run : Report stale cache files and directories without deleting them}';

    protected $description = 'Remove expired entries and empty directories from the file cache';

    private const GRACE_PERIOD_SECONDS = 300;

    public function handle(): int
    {
        $configuredDirectory = config('cache.stores.file.path');
        $directory = is_string($configuredDirectory) ? realpath($configuredDirectory) : false;

        if ($directory === false || ! is_dir($directory) || ! is_writable($directory)) {
            $this->error('The configured file-cache directory is missing or not writable.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $cutoff = time() - self::GRACE_PERIOD_SECONDS;
        $expiredFiles = 0;
        $expiredBytes = 0;
        $emptyDirectories = 0;
        $failures = 0;

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if (! $file->isFile() || $file->isLink() || $file->getFilename() === '.gitignore') {
                continue;
            }

            $path = $file->getPathname();
            $modifiedAt = $file->getMTime();

            if ($modifiedAt >= $cutoff) {
                continue;
            }

            $handle = fopen($path, 'rb');

            if ($handle === false) {
                $this->error("Unable to read a file-cache entry: {$path}");
                $failures++;

                continue;
            }

            $expiration = fread($handle, 10);
            fclose($handle);

            if (! is_string($expiration) || strlen($expiration) !== 10 || ! ctype_digit($expiration)) {
                continue;
            }

            if ((int) $expiration > time()) {
                continue;
            }

            clearstatcache(true, $path);

            if (filemtime($path) !== $modifiedAt) {
                continue;
            }

            $size = filesize($path);

            if (! $dryRun && ! unlink($path)) {
                $this->error("Unable to remove an expired file-cache entry: {$path}");
                $failures++;

                continue;
            }

            $expiredFiles++;
            $expiredBytes += $size === false ? 0 : $size;
        }

        $directories = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($directories as $entry) {
            if (! $entry->isDir() || $entry->isLink() || $entry->getMTime() >= $cutoff) {
                continue;
            }

            $path = $entry->getPathname();
            $contents = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);

            if ($contents->valid()) {
                continue;
            }

            if (! $dryRun && ! rmdir($path)) {
                $this->error("Unable to remove an empty file-cache directory: {$path}");
                $failures++;

                continue;
            }

            $emptyDirectories++;
        }

        $this->info(sprintf(
            '%s %d expired cache file(s) (%d bytes) and %d empty director%s.',
            $dryRun ? 'Found' : 'Pruned',
            $expiredFiles,
            $expiredBytes,
            $emptyDirectories,
            $emptyDirectories === 1 ? 'y' : 'ies',
        ));

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
