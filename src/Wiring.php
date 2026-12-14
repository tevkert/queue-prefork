<?php

namespace Tevkert\QueuePrefork;

use Closure;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Laravel\Horizon\Console\HorizonCommand;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Horizon\SupervisorFactory;
use Tevkert\QueuePrefork\Client\Report;
use Tevkert\QueuePrefork\Console\ProbeCommand;
use Tevkert\QueuePrefork\Horizon\Compatibility;
use Tevkert\QueuePrefork\Horizon\PreforkHorizonCommand;
use Tevkert\QueuePrefork\Horizon\PreforkSupervisorFactory;
use Tevkert\QueuePrefork\Server\RoleGuard;
use Tevkert\QueuePrefork\Support\LineBufferedOutput;
use Tevkert\QueuePrefork\Support\StatusFiles;
use Tevkert\QueuePrefork\Support\Switches;
use Throwable;

/**
 * The container work behind src/hook.php, run from Artisan's "starting" callback: after the
 * application booted, before the command is dispatched.
 */
final class Wiring
{
    public static function starting($artisan, string $role): void
    {
        $app = $artisan->getLaravel();

        try {
            match ($role) {
                'master' => self::master($app),
                'probe' => $artisan->resolve(ProbeCommand::class),
                'child' => self::child($app),
                'stock' => Report::event('UnitStock', ['command' => 'queue:work', 'pid' => getmypid(), 'reason' => Handoff::$stock], Handoff::$stockLevel),
                default => null,
            };
        } catch (Throwable $e) {
            if ($role === 'child') {
                throw $e; // a child that can't be wired must not run as an unwired stock process
            }

            error_log('queue-prefork wiring failed ('.$role.'): '.$e->getMessage());
        }
    }

    private static function master(Application $app): void
    {
        Settings::mergeDefaults($app);
        $app->singleton(Master::class);

        if (self::horizonOff($app) !== null) {
            return;
        }

        $incompatible = Compatibility::commandReasons();

        if ($incompatible !== []) {
            // Loading PreforkHorizonCommand would end in a fatal error. Preflight reports the full list
            // (queue-prefork:doctor); the master runs stock.
            error_log('queue-prefork: Horizon runs stock: '.implode('; ', $incompatible));

            return;
        }

        if (! self::inline($app)) {
            $app->bind(HorizonCommand::class, PreforkHorizonCommand::class);
        }
    }

    /** Supervisors inside the master: the app's own horizon command starts Master, so it must stay the app's. */
    private static function inline(Application $app): bool
    {
        return (bool) $app['config']->get('queue-prefork.horizon_inline', false);
    }

    /** Why Horizon runs stock: an off switch (environment, .env or file), the runtime switch or the config. */
    public static function horizonOff(Application $app): ?string
    {
        $off = Switches::off(base_path(), 'horizon');

        if ($off !== []) {
            return implode('; ', $off);
        }

        if (Settings::enabled($app, 'horizon')) {
            return null;
        }

        return 'switched off ('.Settings::switchSource($app, 'horizon').')';
    }

    private static function child(Application $app): void
    {
        if (self::installedProtocol() !== Runtime::PROTOCOL) {
            // The package was updated under a running template: this child mixes versions. End it;
            // the unit is replaced from a fresh template.
            RoleGuard::shim(72);
        }

        if (Runtime::$output !== 'normal') {
            // Forked Horizon processes share the master's stdout, and shared-log workers one log file:
            // keep each process's lines whole. A normal-mode queue:work worker has its stub's own stdio.
            LineBufferedOutput::attachToStdout();
        }

        if (Runtime::$role === 'horizon-master') {
            self::hostedMaster($app);

            return;
        }

        Settings::mergeDefaults($app);

        $exitCode = null;

        // Artisan::call() inside a job fires CommandFinished too, so this only keeps the exit code.
        // The last one before the kernel terminates is this process's own command.
        $app['events']->listen(CommandFinished::class, function (CommandFinished $event) use (&$exitCode): void {
            $exitCode = (int) $event->exitCode;
        });

        self::whenCommandEnds($app, function () use (&$exitCode): void {
            if ($exitCode !== null && Runtime::$role === 'unit-loop' && Runtime::$statusDir !== null && Runtime::$unitId !== null) {
                StatusFiles::writeIntent(Runtime::$statusDir, Runtime::$unitId, $exitCode);
            }

            RoleGuard::armWatchdog();
        });

        if (Runtime::$role === 'unit-loop') {
            self::supervisorLoop($app);
        } else {
            self::worker($app);
        }
    }

    private static function supervisorLoop(Application $app): void
    {
        $incompatible = Compatibility::reasons();

        if ($incompatible !== []) {
            // This loop booted another Horizon than the master checked (a deploy in between): never load
            // the subclasses. Leaving before hello, with 71, has the master run this supervisor stock and
            // report it (UnitStock); the details go to the log here.
            error_log('queue-prefork: supervisor runs stock: '.implode('; ', $incompatible));
            RoleGuard::shim(71);
        }

        $app->bind(SupervisorFactory::class, PreforkSupervisorFactory::class);
        $app['events']->listen(SupervisorLooped::class, fn () => Link::tick());
        Link::hello();
    }

    private static function worker(Application $app): void
    {
        $events = $app['events'];

        if (Runtime::$stubPid !== null || Runtime::$warmup) {
            // A queue:work worker forked from the shared template, or its warm-up boot. The app has
            // booted and the command hasn't started: the warm-up leaves and the post-boot checks run
            // here, where no event listener can skip them.
            QueueWorkerLink::booted($app);
            $events->listen(Looping::class, fn () => QueueWorkerLink::looping());
        } else {
            $events->listen(Looping::class, [WorkerLink::class, 'looping']);
        }

        $events->listen(WorkerStopping::class, fn () => RoleGuard::armWatchdog());
    }

    /**
     * The Horizon master forked from its host template. Switched off after boot, or
     * unable to wire, it asks the host to run the stock master in its place and leaves before Horizon
     * starts. Whatever runs Horizon's loop then, it ends when the host is gone.
     */
    private static function hostedMaster(Application $app): void
    {
        try {
            Settings::mergeDefaults($app);
            $off = self::horizonOff($app);

            if ($off !== null) {
                Master::handBack($off);
            }

            $incompatible = Compatibility::commandReasons();

            if ($incompatible !== []) {
                Master::handBack(implode('; ', $incompatible));
            }

            $app->singleton(Master::class);

            if (! self::inline($app)) {
                $app->bind(HorizonCommand::class, PreforkHorizonCommand::class);
            }

            self::whenCommandEnds($app, fn () => RoleGuard::armWatchdog());
            $app['events']->listen(MasterSupervisorLooped::class, fn () => $app->make(Master::class)->watchHost());
        } catch (Throwable $e) {
            Master::handBack(get_class($e).': '.$e->getMessage());
        }
    }

    /**
     * Runs $callback once this process's own command is over. Laravel calls the console kernel's
     * terminate() for that command only, never for Artisan::call().
     */
    private static function whenCommandEnds(Application $app, Closure $callback): void
    {
        if (class_exists(Terminating::class)) {
            // Laravel 11.18+, fired before the app's terminating callbacks
            $app['events']->listen(Terminating::class, fn () => $callback());

            return;
        }

        $app->terminating($callback);
    }

    private static function installedProtocol(): int
    {
        $source = (string) @file_get_contents(__DIR__.'/Runtime.php');

        return preg_match('/const PROTOCOL = (\d+);/', $source, $m) ? (int) $m[1] : Runtime::PROTOCOL;
    }
}
