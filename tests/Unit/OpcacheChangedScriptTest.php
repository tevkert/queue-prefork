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

    private function script(string $name, int $mtime): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, '<?php');
        touch($path, $mtime);

        return $path;
    }
}
