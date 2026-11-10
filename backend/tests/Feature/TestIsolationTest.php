<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Guards the guarantees in Tests\TestCase: no real database, no writes to backend/storage. */
class TestIsolationTest extends TestCase
{
    public function test_tests_run_on_in_memory_sqlite(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_uploads_are_written_outside_backend_storage(): void
    {
        $this->uploadsDisk()->put('isolation-check.txt', 'ok');
        $path = realpath($this->uploadsDisk()->path('isolation-check.txt'));

        $this->assertNotFalse($path);
        $this->assertStringStartsWith(realpath(sys_get_temp_dir()), $path);
        $this->assertStringStartsNotWith(realpath(storage_path()), $path);
    }
}
