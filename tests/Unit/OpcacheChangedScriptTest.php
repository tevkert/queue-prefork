<?php

namespace Tevkert\QueuePrefork\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tevkert\QueuePrefork\Server\Opcache;

class OpcacheChangedScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/qp-changed-'.getmypid();
        @mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
    }

    public function test_scripts_as_opcache_compiled_them_are_unchanged(): void
    {
        $this->assertNull(Opcache::changedScript([
            $this->script('a.php', 1_000_000) => ['timestamp' => 1_000_000],
            $this->script('b.php', 2_000_000) => ['timestamp' => 2_000_000],
        ]));
        $this->assertNull(Opcache::changedScript([]));
    }

    public function test_a_file_rewritten_since_it_was_compiled_is_named(): void
    {
        $changed = $this->script('b.php', 2_000_001);

        $this->assertSame($changed, Opcache::changedScript([
            $this->script('a.php', 1_000_000) => ['timestamp' => 1_000_000],
            $changed => ['timestamp' => 2_000_000],
        ]));
        // Older counts too: a deploy that restores files keeps their original times (rsync -t, git checkout of an old tree).
        $this->assertSame($changed, Opcache::changedScript([$changed => ['timestamp' => 2_000_002]]));
    }

    public function test_deleted_files_and_scripts_without_a_timestamp_dont_count(): void
    {
        $this->assertNull(Opcache::changedScript([
            $this->dir.'/deleted.php' => ['timestamp' => 1_000_000],
            $this->script('no-timestamp.php', 1_000_000) => ['timestamp' => 0],
            $this->script('no-key.php', 1_000_000) => [],
        ]));
    }

    public function test_with_a_release_only_the_apps_own_files_outside_storage_count(): void
    {
        mkdir($this->dir.'/app/storage', 0777, true);
        $release = $this->dir.'/app';
        $outside = $this->script('outside.php', 2_000_001);
        $storage = $this->script('app/storage/cache.php', 2_000_001); // written at runtime by a package
        $app = $this->script('app/config.php', 2_000_001);

        try {
            $this->assertNull(Opcache::changedScript([
                $outside => ['timestamp' => 2_000_000],
                $storage => ['timestamp' => 2_000_000],
            ], $release));
            $this->assertSame($app, Opcache::changedScript([
                $outside => ['timestamp' => 2_000_000],
                $storage => ['timestamp' => 2_000_000],
                $app => ['timestamp' => 2_000_000],
            ], $release));
        } finally {
            array_map('unlink', [$storage, $app]);
            rmdir($this->dir.'/app/storage');
            rmdir($this->dir.'/app');
        }
    }

    private function script(string $name, int $mtime): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, '<?php');
        touch($path, $mtime);

        return $path;
    }
}
