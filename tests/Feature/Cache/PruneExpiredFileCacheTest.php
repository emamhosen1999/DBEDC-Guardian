<?php

namespace Tests\Feature\Cache;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PruneExpiredFileCacheTest extends TestCase
{
    private string $cacheDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cacheDirectory = sys_get_temp_dir().'/cache-prune-'.bin2hex(random_bytes(8));
        mkdir($this->cacheDirectory, 0777, true);
        file_put_contents($this->cacheDirectory.'/.gitignore', '*');

        config(['cache.stores.file.path' => $this->cacheDirectory]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->cacheDirectory);

        parent::tearDown();
    }

    public function test_it_removes_only_expired_entries_and_old_empty_directories(): void
    {
        $expired = $this->makeCacheEntry('expired', time() - 600, time() - 600);
        $active = $this->makeCacheEntry('active', time() + 3600, time() - 600);
        $recent = $this->makeCacheEntry('recent', time() - 600, time());
        $invalid = $this->makeCacheEntry('invalid', 'not-an-expiry', time() - 600);
        $emptyDirectory = $this->cacheDirectory.'/empty/child';
        mkdir($emptyDirectory, 0777, true);
        touch($emptyDirectory, time() - 600);
        touch(dirname($emptyDirectory), time() - 600);

        $this->artisan('cache:prune-expired')
            ->expectsOutputToContain('Pruned 1 expired cache file(s)')
            ->assertSuccessful();

        $this->assertFileDoesNotExist($expired);
        $this->assertFileExists($active);
        $this->assertFileExists($recent);
        $this->assertFileExists($invalid);
        $this->assertDirectoryDoesNotExist($emptyDirectory);
        $this->assertDirectoryExists(dirname($emptyDirectory));
        $this->assertFileExists($this->cacheDirectory.'/.gitignore');
    }

    public function test_dry_run_does_not_remove_expired_cache_entries(): void
    {
        $expired = $this->makeCacheEntry('expired', time() - 600, time() - 600);

        $this->artisan('cache:prune-expired', ['--dry-run' => true])
            ->expectsOutputToContain('Found 1 expired cache file(s)')
            ->assertSuccessful();

        $this->assertFileExists($expired);
    }

    public function test_it_is_scheduled_daily_before_other_cache_dependent_maintenance(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains($event->command, 'cache:prune-expired'));

        $this->assertNotNull($event);
        $this->assertSame('10 3 * * *', $event->expression);
    }

    private function makeCacheEntry(string $name, int|string $expiration, int $modifiedAt): string
    {
        $directory = $this->cacheDirectory.'/a1/b1';

        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $path = $directory.'/'.$name;
        $expiry = is_int($expiration) ? sprintf('%010d', $expiration) : $expiration;
        file_put_contents($path, $expiry.serialize($name));
        touch($path, $modifiedAt);

        return $path;
    }
}
