<?php

namespace Tevkert\QueuePrefork\Server;

/** opcache state of the template's shared memory, and what to raise when it runs out. Dependency-free. */
final class Opcache
{
    public static function enabled(): bool
    {
        if (! function_exists('opcache_get_status')) {
            return false;
        }

        $status = @opcache_get_status(false);

        return is_array($status) && ($status['opcache_enabled'] ?? false);
    }

    /**
     * Seconds until the release's bootstrap caches are old enough to be cached: opcache skips files
     * younger than its update protection (2 s), so a template forked right after a deploy would share
     * none of them.
     */
    public static function freshCacheWait(string $release): float
    {
        $newest = 0;

        foreach (glob($release.'/bootstrap/cache/*.php') ?: [] as $file) {
            $newest = max($newest, (int) @filemtime($file));
        }

        return min(2.0, max(0.0, $newest + 2 - microtime(true)));
    }

    /**
     * A cached script whose file changed since opcache compiled it: an in-place deploy (git pull, composer
     * install, artisan's caches) under a running template. Null if none did. A deleted file doesn't count:
     * a cleared view cache or a temporary script isn't a deploy. With $release, only the app's own files
     * outside storage/ count: a package that writes PHP files at runtime would retire every template.
     *
     * @param  array<string, array{timestamp?: int}>|null  $scripts  opcache_get_status(true)['scripts'], or null for this process's
     */
    public static function changedScript(?array $scripts = null, ?string $release = null): ?string
    {
        $scripts ??= self::enabled() ? (opcache_get_status(true)['scripts'] ?? []) : [];
        $root = $release === null ? null : rtrim($release, '/').'/';
        clearstatcache();

        foreach ($scripts as $path => $script) {
            if ($root !== null && (! str_starts_with($path, $root) || str_starts_with($path, $root.'storage/'))) {
                continue;
            }

            $mtime = @filemtime($path);

            if ($mtime !== false && ($script['timestamp'] ?? 0) > 0 && $mtime !== $script['timestamp']) {
                return $path;
            }
        }

        return null;
    }

    public static function report(): array
    {
        if (! self::enabled()) {
            return ['enabled' => false];
        }

        $status = opcache_get_status(false);
        $memory = $status['memory_usage'] ?? [];
        $interned = $status['interned_strings_usage'] ?? [];
        $stats = $status['opcache_statistics'] ?? [];

        return [
            'enabled' => true,
            'used_mb' => round(($memory['used_memory'] ?? 0) / 1048576, 1),
            'free_mb' => round(($memory['free_memory'] ?? 0) / 1048576, 1),
            'interned_used_mb' => round(($interned['used_memory'] ?? 0) / 1048576, 1),
            'interned_free_mb' => round(($interned['free_memory'] ?? 0) / 1048576, 1),
            'cached_scripts' => $stats['num_cached_scripts'] ?? 0,
            'cached_keys' => $stats['num_cached_keys'] ?? 0,
            'max_keys' => $stats['max_cached_keys'] ?? 0,
            'wasted_percent' => round((float) ($memory['current_wasted_percentage'] ?? 0), 1),
            'cache_full' => (bool) ($status['cache_full'] ?? false),
            'restart_pending' => (bool) ($status['restart_pending'] ?? false),
        ];
    }

    /**
     * What to raise when a template's opcache is nearly out of memory or script slots: past that, workers
     * compile the rest of the app into their own memory. (A full interned strings buffer isn't such a
     * case: the strings then go into each script's own shared memory.)
     *
     * @return list<string>
     */
    public static function advice(array $report): array
    {
        $advice = [];
        $free = (float) ($report['free_mb'] ?? 0);
        // The configured size, in whole MB: used + free + wasted, from the rounded wasted percentage.
        $size = round(((float) ($report['used_mb'] ?? 0) + $free) / max(0.01, 1 - (float) ($report['wasted_percent'] ?? 0) / 100));
        $keys = (int) ($report['cached_keys'] ?? 0);
        $maxKeys = (int) ($report['max_keys'] ?? 0); // absent from an older template's report

        if ($free < $size / 10) {
            $advice[] = "opcache memory {$free} of {$size} MB free: raise QUEUE_PREFORK_OPCACHE_MB to at least "
                .(int) (ceil($size * 1.5 / 32) * 32).', then restart the workers';
        }

        if ($maxKeys > 0 && $keys >= $maxKeys * 0.9) {
            $advice[] = "opcache holds {$keys} of {$maxKeys} script keys (QUEUE_PREFORK_MAX_FILES, rounded up to a prime): "
                .'raise it to at least '.(int) (ceil($keys * 1.5 / 10000) * 10000).', then restart the workers';
        }

        if ($advice === [] && ($report['cache_full'] ?? false)) {
            $advice[] = 'opcache is full: raise QUEUE_PREFORK_OPCACHE_MB or QUEUE_PREFORK_MAX_FILES, then restart the workers';
        }

        return $advice;
    }
}
