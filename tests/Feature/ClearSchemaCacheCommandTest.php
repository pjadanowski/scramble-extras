<?php

namespace PawelJadanowski\ScrambleExtras\Tests\Feature;

use PawelJadanowski\ScrambleExtras\SchemaCache;
use PawelJadanowski\ScrambleExtras\Tests\TestCase;

class ClearSchemaCacheCommandTest extends TestCase
{
    public function test_the_command_removes_the_cache_file(): void
    {
        $path = sys_get_temp_dir().'/scramble-extras-clear-'.getmypid().'.php';
        config(['scramble-extras.cache.path' => $path]);

        $cache = app(SchemaCache::class);
        $cache->put('Some\\Data.out', ['fingerprint' => 'x', 'deps' => [], 'array' => []]);
        $cache->flush();
        $this->assertFileExists($path);

        $this->artisan('scramble-extras:cache:clear')->expectsOutput("Cleared cache at $path")->assertSuccessful();

        $this->assertFileDoesNotExist($path);
        $this->assertNull($cache->get('Some\\Data.out'));
    }
}
