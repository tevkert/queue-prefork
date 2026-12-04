<?php

namespace Tevkert\QueuePrefork\Tests\Unit;

use ArrayAccess;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\MasterSupervisor;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tevkert\QueuePrefork\Settings;
use Tevkert\QueuePrefork\Tests\Fixtures\ArrayConfig;

class SettingsTest extends TestCase
{
    /** Horizon's Redis connection: the keys it holds, and whether it's down. */
    private object $redis;

    protected function setUp(): void
    {
        $this->redis = new class
        {
            public array $keys = [];

            public bool $down = false;

            public ?string $connection = null;

            public function connection(?string $name = null): static
            {
                if ($this->down) {
                    throw new RuntimeException('Connection refused');
                }

                $this->connection = $name;

                return $this;
            }

            public function get(string $key): ?string
            {
                return $this->keys[$key] ?? null;
            }

            public function set(string $key, string $value): void
            {
                $this->keys[$key] = $value;
            }

            public function del(string $key): void
            {
                unset($this->keys[$key]);
            }
        };

        Redis::swap($this->redis);
        MasterSupervisor::determineNameUsing(fn () => 'web-1');
    }

    protected function tearDown(): void
    {
        Redis::clearResolvedInstance('redis');
        MasterSupervisor::$nameResolver = null;
    }

    public function test_without_a_switch_the_config_decides_for_the_package_and_each_mode(): void
    {
        $app = $this->app(['enabled' => true, 'queue_work' => false, 'horizon' => true]);

        $this->assertTrue(Settings::enabled($app));
        $this->assertFalse(Settings::enabled($app, 'queue-work'));
        $this->assertTrue(Settings::enabled($app, 'horizon'));
        $this->assertSame('config', Settings::switchSource($app, 'queue-work'));
    }

    public function test_a_mode_missing_from_the_config_is_on_and_the_package_off_turns_every_mode_off(): void
    {
        $this->assertTrue(Settings::enabled($this->app(['enabled' => true]), 'horizon'));

        $off = $this->app(['enabled' => false, 'queue_work' => true, 'horizon' => true]);
        $this->assertFalse(Settings::enabled($off));
        $this->assertFalse(Settings::enabled($off, 'queue-work'));
        $this->assertFalse(Settings::enabled($off, 'horizon'));
    }

    public function test_the_switch_wins_over_the_config_either_way(): void
    {
        $this->redis->keys['prefork:switch:web-1'] = 'enable';
        $app = $this->app(['enabled' => false]);
        $this->assertTrue(Settings::enabled($app));
        $this->assertSame('switch', Settings::switchSource($app));
        $this->assertSame('horizon', $this->redis->connection, 'the switch lives on Horizon\'s connection');

        $this->redis->keys['prefork:switch:web-1'] = 'disable';
        $this->assertFalse(Settings::enabled($this->app(['enabled' => true])));
    }

    public function test_this_hosts_switch_wins_over_the_all_hosts_switch(): void
    {
        $this->redis->keys['prefork:switch:*'] = 'disable';
        $this->assertSame('disable', Settings::switchValue());

        $this->redis->keys['prefork:switch:web-1'] = 'enable';
        $this->assertSame('enable', Settings::switchValue());

        $this->redis->keys['prefork:switch:other-host'] = 'disable';
        $this->assertSame('enable', Settings::switchValue(), 'another host\'s switch doesn\'t count');
    }

    public function test_between_the_package_and_a_mode_a_disable_wins(): void
    {
        $app = $this->app(['enabled' => true]);

        $this->redis->keys['prefork:switch:web-1'] = 'enable';
        $this->redis->keys['prefork:switch:*:horizon'] = 'disable';
        $this->assertFalse(Settings::enabled($app, 'horizon'));
        $this->assertTrue(Settings::enabled($app, 'queue-work'));
        $this->assertTrue(Settings::enabled($app), 'a mode\'s switch leaves the package on');

        $this->redis->keys = ['prefork:switch:*' => 'disable', 'prefork:switch:web-1:queue-work' => 'enable'];
        $this->assertFalse(Settings::enabled($app, 'queue-work'));
    }

    public function test_the_source_is_the_switch_only_for_what_a_switch_covers(): void
    {
        $app = $this->app(['enabled' => true]);
        $this->redis->keys['prefork:switch:*:horizon'] = 'disable';

        $this->assertSame('switch', Settings::switchSource($app, 'horizon'));
        $this->assertSame('config', Settings::switchSource($app, 'queue-work'));
        $this->assertSame('config', Settings::switchSource($app));
    }

    public function test_the_packages_switch_enables_a_mode_its_config_turns_off(): void
    {
        // The switch wins over config as a whole: `queue-prefork:switch enable` after a rollback turns on
        // a mode that config turns off, until `queue-prefork:switch clear`.
        $app = $this->app(['enabled' => true, 'horizon' => false]);
        $this->assertFalse(Settings::enabled($app, 'horizon'));

        $this->redis->keys['prefork:switch:web-1'] = 'enable';
        $this->assertTrue(Settings::enabled($app, 'horizon'));
    }

    public function test_values_other_than_enable_and_disable_are_ignored(): void
    {
        $this->redis->keys['prefork:switch:web-1'] = 'off';
        $this->redis->keys['prefork:switch:web-1:horizon'] = '';

        $this->assertNull(Settings::switchValue('horizon'));
        $this->assertTrue(Settings::enabled($this->app(['enabled' => true]), 'horizon'));
    }

    public function test_with_redis_down_the_config_decides(): void
    {
        $this->redis->keys['prefork:switch:web-1'] = 'disable';
        $this->redis->down = true;

        $this->assertNull(Settings::switchValue());
        $this->assertTrue(Settings::enabled($this->app(['enabled' => true])));
        $this->assertSame('config', Settings::switchSource($this->app(['enabled' => true])));
    }

    public function test_setting_the_switch_writes_this_hosts_or_the_all_hosts_key(): void
    {
        Settings::setSwitch('disable', false);
        Settings::setSwitch('enable', true, 'queue-work');

        $this->assertSame(['prefork:switch:web-1' => 'disable', 'prefork:switch:*:queue-work' => 'enable'], $this->redis->keys);
        $this->assertSame('horizon', $this->redis->connection);
    }

    public function test_clearing_the_packages_switch_clears_the_modes_too_on_that_scope_only(): void
    {
        $all = ['prefork:switch:*' => 'disable', 'prefork:switch:*:queue-work' => 'disable', 'prefork:switch:*:horizon' => 'disable'];
        $this->redis->keys = $all + ['prefork:switch:web-1' => 'enable', 'prefork:switch:web-1:queue-work' => 'enable', 'prefork:switch:web-1:horizon' => 'enable'];

        Settings::setSwitch(null, false);
        $this->assertSame($all, $this->redis->keys);

        Settings::setSwitch(null, true, 'horizon');
        $this->assertSame(['prefork:switch:*' => 'disable', 'prefork:switch:*:queue-work' => 'disable'], $this->redis->keys);
    }

    public function test_merging_the_defaults_keeps_what_the_app_set(): void
    {
        $config = new ArrayConfig(['queue-prefork' => ['horizon' => false, 'opcache' => ['memory_consumption' => 256]]]);
        Settings::mergeDefaults($this->app(config: $config));

        $this->assertFalse($config->get('queue-prefork.horizon'));
        $this->assertSame(256, $config->get('queue-prefork.opcache.memory_consumption'));
        $this->assertTrue($config->has('queue-prefork.opcache.interned_strings_buffer'), 'a nested default the app left out');
        $this->assertSame(15, $config->get('queue-prefork.exit_grace'));
        $this->assertFalse($config->get('queue-prefork.allow_unprofiled_workers'));
    }

    private function app(array $settings = [], ?ArrayConfig $config = null): Application
    {
        $config ??= new ArrayConfig(['queue-prefork' => $settings]);
        $app = $this->createStubForIntersectionOfInterfaces([Application::class, ArrayAccess::class]);
        $app->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'config' ? $config : null);

        return $app;
    }
}
