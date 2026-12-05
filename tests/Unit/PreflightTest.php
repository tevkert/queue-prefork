<?php

namespace Tevkert\QueuePrefork\Tests\Unit;

use ArrayAccess;
use Illuminate\Contracts\Foundation\Application;
use Laravel\Horizon\MasterSupervisorCommands\AddSupervisor;
use Laravel\Horizon\ProcessPool;
use Laravel\Horizon\SupervisorCommandString;
use Laravel\Horizon\SupervisorFactory;
use Laravel\Horizon\WorkerCommandString;
use PHPUnit\Framework\TestCase;
use Tevkert\QueuePrefork\Horizon\Compatibility;
use Tevkert\QueuePrefork\Preflight;
use Tevkert\QueuePrefork\Tests\Fixtures\ArrayConfig;

class PreflightTest extends TestCase
{
    private const DISABLED = 'pcntl_fork,cli_set_process_title';

    private string $base;

    private string $supervisorCommand;

    private string $workerCommand;

    /** @var list<string> what this host's PHP makes check() report whatever the test does */
    private array $hostReasons;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/qp-preflight-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->base, 0700, true);
        file_put_contents($this->base.'/artisan', "<?php\n// the app's entry script\n");

        $this->supervisorCommand = SupervisorCommandString::$command;
        $this->workerCommand = WorkerCommandString::$command;
        putenv('BLACKFIRE_QUERY');
        $this->hostReasons = Preflight::extensions([]);
    }

    protected function tearDown(): void
    {
        SupervisorCommandString::$command = $this->supervisorCommand;
        WorkerCommandString::$command = $this->workerCommand;
        putenv('BLACKFIRE_QUERY');
        exec('rm -rf '.escapeshellarg($this->base));
    }

    public function test_a_supported_host_with_horizons_own_command_strings_passes(): void
    {
        $this->assertSame([], $this->withoutHostReasons(Preflight::check($this->app(), probes: false)));
    }

    public function test_a_host_that_passes_probes_both_entries(): void
    {
        $this->skipUnlessCleanHost();
        $this->entry('file_put_contents(__DIR__."/probed", $argv[2]."\n", FILE_APPEND); echo json_encode(["ok" => true]);');

        $this->assertSame([], Preflight::check($this->app()));
        $this->assertSame("--role=unit-loop\n--role=worker\n", file_get_contents($this->base.'/probed'));
    }

    public function test_the_probes_run_only_when_everything_else_passed(): void
    {
        $this->entry('touch(__DIR__."/probed");');
        putenv('BLACKFIRE_QUERY=signature=abc');

        Preflight::check($this->app());
        $this->assertFileDoesNotExist($this->base.'/probed');
    }

    public function test_disabled_functions_run_stock(): void
    {
        // disable_functions can only be set when PHP starts: run this test's other half in a PHP that has it.
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'disable_functions='.self::DISABLED, dirname(__DIR__, 2).'/vendor/bin/phpunit',
                '--colors=never', '--filter', 'test_with_disabled_functions', __FILE__,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['QP_TEST_DISABLED_FUNCTIONS' => '1'] + getenv(),
        );
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), $output);
        // Passed, not skipped. A floor Horizon on PHP 8.4+ adds deprecations from its own code: "OK, but there were issues!".
        $this->assertMatchesRegularExpression('/^(OK \(1 test, [1-9]|Tests: 1, Assertions: [1-9])/m', $output);
    }

    /** The half of test_disabled_functions_run_stock that runs in a PHP with disable_functions set. */
    public function test_with_disabled_functions(): void
    {
        if (getenv('QP_TEST_DISABLED_FUNCTIONS') !== '1') {
            $this->markTestSkipped('runs inside test_disabled_functions_run_stock');
        }

        $this->assertSame(
            ['pcntl_fork() is unavailable', 'cli_set_process_title() is unavailable'],
            $this->withoutHostReasons(Preflight::check($this->app(), probes: false)),
        );
    }

    public function test_an_app_that_binds_horizons_classes_itself_runs_stock_unless_its_supervisors_run_inline(): void
    {
        $app = $this->app(bound: [SupervisorFactory::class, AddSupervisor::class, ProcessPool::class]);

        $this->assertSame([
            'the app binds Laravel\Horizon\SupervisorFactory itself',
            'the app binds Laravel\Horizon\MasterSupervisorCommands\AddSupervisor itself',
            'the app binds Laravel\Horizon\ProcessPool itself',
        ], $this->withoutHostReasons(Preflight::check($app, probes: false)));

        // Inline mode expects the app's own bindings and checks the classes it uses instead: with the
        // installed Horizon that's nothing (CompatibilityTest covers what it checks).
        $this->assertSame(
            Compatibility::inlineReasons(),
            $this->withoutHostReasons(Preflight::check($app, probes: false, inline: true)),
        );
    }

    public function test_inline_mode_still_checks_the_entry_scripts(): void
    {
        WorkerCommandString::$command = "exec @php {$this->base}/missing horizon:work";

        $this->assertContains(
            "worker entry script {$this->base}/missing not found",
            Preflight::check($this->app(), probes: false, inline: true),
        );
    }

    public function test_a_command_string_the_package_cant_fork_from_runs_stock(): void
    {
        SupervisorCommandString::$command = 'exec @php artisan horizon:supervisor --tries=3';

        $this->assertSame(
            ['unsupported supervisor command string [exec @php artisan horizon:supervisor --tries=3]'],
            $this->withoutHostReasons(Preflight::check($this->app(), probes: false)),
        );
    }

    public function test_the_entry_script_is_found_relative_to_the_app_or_by_its_absolute_path(): void
    {
        mkdir($this->base.'/bin');
        file_put_contents($this->base.'/bin/horizon', "<?php\n");
        SupervisorCommandString::$command = '@php bin/horizon horizon:supervisor';
        WorkerCommandString::$command = "exec @php {$this->base}/bin/horizon horizon:work";
        $this->assertSame([], $this->withoutHostReasons(Preflight::check($this->app(), probes: false)));

        WorkerCommandString::$command = "exec @php {$this->base}/missing horizon:work";
        $this->assertSame(
            ["worker entry script {$this->base}/missing not found"],
            $this->withoutHostReasons(Preflight::check($this->app(), probes: false)),
        );
    }

    public function test_an_entry_script_that_reads_its_arguments_with_getopt_runs_stock(): void
    {
        file_put_contents($this->base.'/artisan', "<?php\n\$options = getopt('', ['queue:']);\n");

        $this->assertSame([
            "supervisor entry script {$this->base}/artisan calls getopt(), which can't see a forked child's arguments",
            "worker entry script {$this->base}/artisan calls getopt(), which can't see a forked child's arguments",
        ], $this->withoutHostReasons(Preflight::check($this->app(), probes: false)));
    }

    public function test_a_blackfire_profile_runs_stock(): void
    {
        $this->assertNotContains('BLACKFIRE_QUERY is set', Preflight::extensions([]));

        putenv('BLACKFIRE_QUERY=signature=abc');
        $this->assertSame([...$this->hostReasons, 'BLACKFIRE_QUERY is set'], Preflight::extensions([]));
        $this->assertContains('BLACKFIRE_QUERY is set', Preflight::check($this->app(), probes: false));
    }

    public function test_both_entries_are_probed_with_the_probe_role(): void
    {
        // Output before the last line is ignored, as a booting app may print something first.
        $this->entry('echo "booting\n", json_encode(["ok" => getenv("HP_ROLE") === "probe" && $argv[1] === "hp:probe"]), "\n";');

        $this->assertSame([], Preflight::probes($this->app()));
    }

    public function test_a_probe_runs_the_entry_script_its_command_string_names(): void
    {
        mkdir($this->base.'/bin');
        file_put_contents($this->base.'/bin/horizon', "<?php\necho json_encode(['ok' => false]);\n");
        $this->entry('echo json_encode(["ok" => true]);');
        WorkerCommandString::$command = 'exec @php bin/horizon horizon:work';

        $reasons = Preflight::probes($this->app());
        $this->assertCount(1, $reasons);
        $this->assertStringStartsWith('probe of bin/horizon (worker) failed:', $reasons[0]);
    }

    public function test_a_probe_that_fails_names_the_entry_and_its_output(): void
    {
        $this->entry('fwrite(STDERR, "Class \"App\\\\Kernel\" not found"); exit(255);');

        // Only the start and the entry's own words: a PHP startup warning (Xdebug, a deprecated ini) can come first.
        $reasons = Preflight::probes($this->app());
        $this->assertCount(2, $reasons);

        foreach (['unit-loop', 'worker'] as $i => $role) {
            $this->assertStringStartsWith("probe of artisan ({$role}) failed:", $reasons[$i]);
            $this->assertStringContainsString('Class "App\Kernel" not found', $reasons[$i]);
        }
    }

    public function test_a_probe_that_doesnt_report_ok_fails(): void
    {
        $this->entry('echo json_encode(["ok" => $argv[2] !== "--role=worker"]);');

        $reasons = Preflight::probes($this->app());
        $this->assertCount(1, $reasons);
        $this->assertStringStartsWith('probe of artisan (worker) failed:', $reasons[0]);
        $this->assertStringContainsString('{"ok":false}', $reasons[0]);
    }

    public function test_a_command_string_that_cant_be_split_fails_its_probe(): void
    {
        $this->entry('echo json_encode(["ok" => true]);');
        WorkerCommandString::$command = "exec @php 'artisan horizon:work";

        $this->assertSame(
            ["probe of the worker entry failed: Unterminated quote in: exec php 'artisan horizon:work"],
            Preflight::probes($this->app()),
        );
    }

    private function entry(string $code): void
    {
        file_put_contents($this->base.'/artisan', "<?php\n{$code}\n");
    }

    /**
     * Drops what this host adds whatever the test does: PID 1 (PHPUnit in a container without an init)
     * and the fork-unsafe extensions its PHP loads.
     *
     * @param  list<string>  $reasons
     * @return list<string>
     */
    private function withoutHostReasons(array $reasons): array
    {
        return array_values(array_filter(
            $reasons,
            fn ($reason) => ! str_contains($reason, 'PID 1') && ! in_array($reason, $this->hostReasons, true),
        ));
    }

    /** check() runs the probes only when nothing else stops it. */
    private function skipUnlessCleanHost(): void
    {
        if (getmypid() === 1 || $this->hostReasons !== []) {
            $this->markTestSkipped('this host runs stock whatever the app does: '.implode('; ', $this->hostReasons ?: ['PID 1']));
        }
    }

    /** @param  list<string>  $bound */
    private function app(array $bound = []): Application
    {
        $config = new ArrayConfig(['queue-prefork' => []]);
        $base = $this->base;
        $app = $this->createStubForIntersectionOfInterfaces([Application::class, ArrayAccess::class]);
        $app->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'config' ? $config : null);
        $app->method('bound')->willReturnCallback(fn ($abstract) => in_array($abstract, $bound, true));
        $app->method('basePath')->willReturnCallback(fn ($path = '') => $base.($path === '' ? '' : '/'.$path));

        return $app;
    }
}
