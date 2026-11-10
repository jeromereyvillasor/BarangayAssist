<?php

namespace Tests;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Every test runs fully isolated from the real application data:
 *
 * - Database: the suite refuses to run unless the connection is in-memory
 *   SQLite (phpunit.xml), so it can never touch barangayassist_db.
 * - Storage: the private disks are replaced by a fresh directory under the
 *   system temp folder and deleted afterwards. (Storage::fake() would write
 *   inside backend/storage/framework/testing, which is avoided on purpose.)
 * - Network: outgoing HTTP requests fail unless the test fakes them with
 *   Http::fake(), so no test can reach an external AI service.
 */
abstract class TestCase extends BaseTestCase
{
    /** Disks that may hold resident files. */
    private const ISOLATED_DISKS = ['uploads', 'local'];

    private ?string $isolatedStorageRoot = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guardAgainstRealDatabase();
        $this->isolateStorage();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if ($this->isolatedStorageRoot !== null) {
            File::deleteDirectory($this->isolatedStorageRoot);
            $this->isolatedStorageRoot = null;
        }

        parent::tearDown();
    }

    /** The isolated disk that stores resident attachments. */
    protected function uploadsDisk(): FilesystemAdapter
    {
        return Storage::disk(config('barangayassist.uploads.disk'));
    }

    private function guardAgainstRealDatabase(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException(
                'Tests must run on the in-memory SQLite database configured in phpunit.xml, never on '
                .$connection->getDatabaseName().'. Check that no environment variable overrides DB_CONNECTION or DB_DATABASE.'
            );
        }
    }

    private function isolateStorage(): void
    {
        $this->isolatedStorageRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'barangayassist-tests'.DIRECTORY_SEPARATOR.Str::uuid();

        $disks = array_unique([...self::ISOLATED_DISKS, config('barangayassist.uploads.disk')]);
        foreach ($disks as $disk) {
            Storage::set($disk, Storage::createLocalDriver([
                'root' => $this->isolatedStorageRoot.DIRECTORY_SEPARATOR.$disk,
                'throw' => true,
            ]));
        }
    }
}
