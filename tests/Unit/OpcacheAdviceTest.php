<?php

namespace Tevkert\QueuePrefork\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tevkert\QueuePrefork\Console\StatusCommand;
use Tevkert\QueuePrefork\Server\Opcache;

class OpcacheAdviceTest extends TestCase
{
    private const ROOMY = [
        'enabled' => true, 'used_mb' => 70.0, 'free_mb' => 122.0, 'wasted_percent' => 0.0,
        'cached_keys' => 9000, 'max_keys' => 32531, 'cache_full' => false,
    ];

    public function test_a_template_with_room_to_spare_or_no_opcache_gets_no_advice(): void
    {
        $this->assertSame([], Opcache::advice(self::ROOMY));
        $this->assertSame([], Opcache::advice(['enabled' => false]));
    }

    public function test_memory_under_a_tenth_free_names_the_setting_and_a_larger_size(): void
    {
        $this->assertSame([], Opcache::advice(['used_mb' => 90.0, 'free_mb' => 10.0] + self::ROOMY));

        $this->assertSame(
            ['opcache memory 7 of 192 MB free: raise QUEUE_PREFORK_OPCACHE_MB to at least 288, then restart the workers'],
            Opcache::advice(['used_mb' => 185.0, 'free_mb' => 7.0] + self::ROOMY),
        );

        $this->assertStringContainsString('at least 256,', Opcache::advice(['used_mb' => 155.0, 'free_mb' => 5.0] + self::ROOMY)[0]);
    }

    public function test_wasted_memory_counts_towards_the_size(): void
    {
        // 64 MB configured, 71.9 % of it wasted: used + free alone would make it look like 18 MB.
        $this->assertSame(
            ['opcache memory 0.1 of 64 MB free: raise QUEUE_PREFORK_OPCACHE_MB to at least 96, then restart the workers'],
            Opcache::advice(['used_mb' => 17.9, 'free_mb' => 0.1, 'wasted_percent' => 71.9] + self::ROOMY),
        );
    }

    public function test_the_advised_size_is_always_above_the_configured_one(): void
    {
        foreach ([8, 32, 64, 128, 192, 256, 512] as $configured) {
            foreach ([0, 20, 50, 90] as $wasted) {
                $free = 0.5;
                $used = $configured * (1 - $wasted / 100) - $free;
                $advice = Opcache::advice(['used_mb' => $used, 'free_mb' => $free, 'wasted_percent' => $wasted] + self::ROOMY);

                $this->assertCount(1, $advice, "{$configured} MB, {$wasted} % wasted");
                $this->assertMatchesRegularExpression('/at least (\d+),/', $advice[0]);
                preg_match('/at least (\d+),/', $advice[0], $m);
                $this->assertGreaterThan($configured, (int) $m[1], "{$configured} MB, {$wasted} % wasted");
            }
        }
    }

    public function test_script_keys_from_nine_tenths_of_the_limit(): void
    {
        $this->assertSame([], Opcache::advice(['cached_keys' => 29277] + self::ROOMY));

        $this->assertSame(
            ['opcache holds 29278 of 32531 script keys (QUEUE_PREFORK_MAX_FILES, rounded up to a prime): raise it to at least 50000, then restart the workers'],
            Opcache::advice(['cached_keys' => 29278] + self::ROOMY),
        );

        $this->assertSame([], Opcache::advice(['cached_keys' => 6299, 'max_keys' => 7000] + self::ROOMY));
        $this->assertStringContainsString('at least 10000,', Opcache::advice(['cached_keys' => 6300, 'max_keys' => 7000] + self::ROOMY)[0]);
        $this->assertStringContainsString('at least 20000,', Opcache::advice(['cached_keys' => 6700, 'max_keys' => 7000] + self::ROOMY)[0]);
    }

    public function test_full_without_a_known_cause_still_warns_once(): void
    {
        $generic = 'opcache is full: raise QUEUE_PREFORK_OPCACHE_MB or QUEUE_PREFORK_MAX_FILES, then restart the workers';

        $this->assertSame([$generic], Opcache::advice(['cache_full' => true] + self::ROOMY));
        $this->assertNotContains($generic, Opcache::advice(['cache_full' => true, 'free_mb' => 1.0] + self::ROOMY));
    }

    public function test_an_older_templates_report_without_key_counts_skips_that_check(): void
    {
        $report = ['cached_keys' => 32531] + self::ROOMY;
        unset($report['max_keys']);

        $this->assertSame([], Opcache::advice($report));
    }

    public function test_status_advises_for_horizons_template_and_each_queue_work_template_but_a_retiring_one(): void
    {
        $full = ['used_mb' => 185.0, 'free_mb' => 7.0] + self::ROOMY;
        $advice = StatusCommand::opcacheAdvice(['template' => ['opcache' => $full]], [
            ['pid' => 7, 'opcache' => $full],
            ['pid' => 8, 'opcache' => self::ROOMY],
            ['pid' => 9, 'opcache' => $full, 'retiring' => true],
        ]);

        $this->assertCount(2, $advice);
        $this->assertStringStartsWith('Horizon template: opcache memory 7 of 192 MB free', $advice[0]);
        $this->assertStringStartsWith('queue:work template 7: opcache memory 7 of 192 MB free', $advice[1]);

        $this->assertSame([], StatusCommand::opcacheAdvice(null, []));
        $this->assertSame([], StatusCommand::opcacheAdvice(['template' => ['opcache' => null]], [['pid' => 7]]));
    }
}
