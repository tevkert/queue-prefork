# Changelog

All notable changes to this project are documented here. The project uses [Semantic Versioning](https://semver.org/).

## [1.5.0] - 2026-12-14

- **Stock `queue:work` workers reach the app:** a `queue:work` worker that fell back to stock only wrote a line to stderr, which usually ends up in a process manager log nobody reads. A worker held stock by its template, for example by the crash breaker, wrote nothing for the whole 15 minutes. Once it boots, such a worker now sends the same `queue-prefork.UnitStock` event as Horizon and writes it to the app's log, with the reason. It goes out at most once a minute per reason, and as a warning when the app logs to stdout/stderr without FFI. Off switches, `--once` and `--stop-when-empty` send nothing. Contributed by Serbin Yaroslav (#16).
- **Doctor catches a too-small opcache:** when `QUEUE_PREFORK_OPCACHE_MB` is no larger than `QUEUE_PREFORK_INTERNED_MB`, PHP stops every template at startup and all workers run stock. `queue-prefork:doctor` now reports Horizon and `queue:work` as stock in that case, names the setting to raise, and exits 1. Contributed by Serbin Yaroslav (#17).

## [1.4.1] - 2026-12-08

- **Fresh templates after an in-place deploy:** opcache doesn't share a file newer than the process it runs in, and a forked worker counts as started when its `queue:work` template did. After an in-place deploy (files updated in the same directory, as `git pull` and `composer install` do), every file newer than the running template was compiled into each worker's own memory until the template retired. After an update to a laravel/framework release newer than the template, 8 workers used 330 MB instead of 180 MB. A template now retires when the app's files changed, and new workers fork from a fresh one. Zero-downtime deploys and Horizon weren't affected. A worker started while its template retires, for example during `queue-prefork:retire`, now reaches the new template instead of running stock. Contributed by Serbin Yaroslav (#15).

## [1.4.0] - 2026-12-06

- **Opcache advice in status:** when a template's opcache runs out of memory or script slots, forked workers compile the rest of the app into their own memory, and nothing said so. `queue-prefork:status` now warns when less than a tenth of either is left, names the setting to raise (`QUEUE_PREFORK_OPCACHE_MB` or `QUEUE_PREFORK_MAX_FILES`) and a value, and adds the advice to `--json` as `opcache_advice`. The exit code is unchanged. Contributed by Serbin Yaroslav (#14).
- **Tests:** unit tests for Preflight and Settings. Contributed by Serbin Yaroslav (#13).

## [1.3.0] - 2026-12-05

- **Status catches every worker that runs stock:** `queue-prefork:status` exits 1 while anything runs stock, so it can serve as a monitoring check. It missed two cases: a `queue:work` worker that fell back to stock on its own (its template refused it or was retiring, or a Blackfire profile was being taken), and a Horizon that ran stock from the start, whose status line disappeared after 30 seconds. Status now marks each worker as `forked` or `stock` by its parent process, warns about the stock ones with their pids, and exits 1 for them (Linux). A stock Horizon keeps its status line with the reason. **A check that was green may start alerting:** every worker running stock now counts, also when prefork is switched off on purpose for Horizon or `queue:work`. With supervisors inside the master, workers finishing their last job after `horizon:terminate` show as stock for that short time. Contributed by Serbin Yaroslav (#11).
- **Control socket in spawned templates:** when the master spawns its template (macOS, or Linux when the master can't be handed off), every fork server, supervisor loop and worker kept a copy of the master's control socket for its whole life. Nothing read from it, but the template now closes it (with FFI) (#12).
- **Development:** PHPStan (level 5) and Pint run in CI; `composer analyse`, `composer lint` and `composer format` run them locally. Contributed by Serbin Yaroslav (#9, #10).

## [1.2.0] - 2026-11-20

- **Supervisors inside the master:** some apps run their Horizon supervisors in the master process instead of one process each, which saves a process, and its Redis connections, per supervisor. Such an app had to run stock. With `QUEUE_PREFORK_HORIZON_INLINE=true`, a call to `Master::start()` in the app's own `horizon` command and the `ForksWorkersFromTemplate` trait on its process pool, the template forks those supervisors' workers directly. Every failure falls back to stock workers, as elsewhere. Apps that don't opt in run exactly as before. Contributed by Volodymyr Shandak (#7, #8).
- **Paused workers after a restart:** a Horizon worker paused before its first loop, then continued, came back paused after its next restart (for example after `maxJobs` or `maxTime`) and took no jobs until the next pause and continue. It now restarts in the latest state.

## [1.1.2] - 2026-11-20

- **Stack traces in Flare, Sentry and Nightwatch:** a forked worker's stack trace ends in the launcher the template was started from, not in `artisan`. The launcher was a copy outside `vendor/`, so error trackers counted it as the app's own code. Flare drops every frame above the first frame of the app's code, so for a job failing in vendor code (a package's job, for example) only the launcher was left. Sentry marked it as the app's code, and Nightwatch placed such exceptions there. Templates now start through a link to the package's own `bin/template.php`, so traces name it in `vendor/`, and error trackers see the trace as in stock. Reported by Funsho Arashi (#5).

## [1.1.1] - 2026-11-19

- **Workers survive `Artisan::call()`:** Laravel fires `CommandFinished` for `Artisan::call()` too, and the package armed its exit watchdog on that event. A job that ran an Artisan command and kept working for more than 15 seconds (`exit_grace`) had its worker killed mid-job, in Horizon and in plain `queue:work` alike. The job wasn't marked failed; it ran again after `retry_after`. The watchdog is now armed when the console kernel terminates, which Laravel does only for the process's own command. Contributed by Ali Gulzar (#4).

## [1.1.0] - 2026-11-18

- **Any Horizon 5 release:** prefork no longer turns off on a Horizon minor newer than the last tested one, as it did on 5.51 and 5.52. Instead it checks the Horizon classes it extends: every method it overrides must be declared as in Horizon 5.23–5.52, and every method and property it uses must still be there and public. If anything differs, Horizon runs stock, and `queue-prefork:doctor` names what changed. A changed signature can no longer stop Horizon with a fatal error either, because the check runs before the package's subclasses load.
- **`allow_untested_horizon` is removed;** it has nothing left to allow. Setting it does nothing.
- **Tested with Horizon 5.52.** A new CI workflow checks Packagist daily and runs the full CI, Docker suites included, once on each new Horizon release, the day it comes out.

## [1.0.5] - 2026-11-09

- **Horizon log lines stay whole:** forked Horizon processes share the master's stdout, and `queue:work` writes each job line in three or four pieces, so with several workers busy the pieces interleaved mid-line, which broke anything that reads the log line by line. Each forked process now holds its stdout until the newline and writes the line in one piece (up to 4 KB). Shared-log `queue:work` workers get the same. Workers with their own stdout, and stderr everywhere, are as before. Contributed by Dan Krieger (#1, #2).
- **README:** the line-at-a-time stdout is listed under "Limitations and differences from stock".

## [1.0.4] - 2026-10-29

- **gRPC with fork support:** a template no longer refuses the epoll set and eventfd that gRPC's poller holds from PHP startup when `grpc.enable_fork_support=1` is on, since gRPC rebuilds them in each fork, as it already does its threads. On hosts that load ext-grpc, such as Laravel Cloud, `QUEUE_PREFORK_ALLOW_DESCRIPTORS=anon_inode:*` is no longer needed. Any other descriptor is still flagged.
- **`queue-prefork:doctor`:** the `queue:work` line includes the extensions a template refuses, so it says "stock" with the reason on a host with New Relic or gRPC without fork support, where it said "prefork" before. In shared-log mode the FFI install line is marked optional rather than a fix.
- **`queue-prefork:doctor` in containers:** run with `docker exec`, the doctor isn't PID 1 itself, so it said "prefork" for a container whose command is `php artisan horizon` or `queue:work`, which runs stock as PID 1. It now reads PID 1's command line and reports that, with the fix: give the container an init.
- **README:** a Laravel Cloud section with measurements, Docker's `init: true` for a container that runs Horizon or `queue:work` as its command, and the doctor moved to after the deploy, on a server the workers run on.

## [1.0.3] - 2026-10-29

- **The fallback reason:** a template that turns a worker away before reading its request (out of descriptors, or retiring during a deploy) closes the connection at once, so the request can fail to send. The stub now reads the template's reply and reports its reason instead of "send to the template failed". The worker falls back to stock as before.
- **Tests:** the `queue:work` lifecycle tests start from fresh workers in both Docker stacks. A worker that had run `Concurrency::run` on the fork driver could SIGKILL itself at a supervisord reload, which made one test fail now and then.

## [1.0.2] - 2026-10-28

- **`queue-prefork:status`** counts only the worker trees' own processes. Any other process in the app's folder whose command line mentioned Horizon or a template (the scheduler's `horizon:snapshot`, `horizon:status`, a tinker session) showed up as a master or a template, with its memory in the total.
- **Deploys:** the templates and the Horizon master load the package's classes when they start. A deploy that replaces or removes the package's files while they still run can't make one load a class from another version at shutdown, or fail to load it and keep the master from exiting.

## [1.0.1] - 2026-10-28

- **PHP 8.2 and 8.3:** forked processes no longer read their parent's `/proc/self`. Before PHP 8.4 a fork keeps its parent's realpath cache, so a worker copying its supervisor's ignored signals (as under `nohup`) read the template's instead of its own. PHP 8.4 and later weren't affected.
- **CI fixes:** the test jobs load only the extensions the package needs (the runner's php-zmq holds an eventfd that a template won't fork with), have a 20-minute limit, and the Mechanics tests skip cleanly without FFI.

## [1.0.0] - 2026-10-28

First release: Laravel queue workers run as forks of a template process that shares their compiled code through one opcache. It's on once installed, with safety checks and a fallback to stock workers, and supports Laravel 11–13.

- **Plain `queue:work`** under supervisord, systemd or an init: each worker is forked from a shared, pre-warmed template, and the process your supervisor started stays as a small `/bin/sh` stub with the same pid, signals and exit status. Needs FFI for the CLI; Linux without FFI writes worker output to a shared, rotated log.
- **Horizon 5.23–5.50:** supervisors and workers are forked from an idle template, with one small fork server per supervisor. On Linux the master is forked too: the process your process manager started becomes the template and keeps its pid.
- **Switches:** on by default; `QUEUE_PREFORK=false` turns everything off, and `QUEUE_PREFORK_QUEUE_WORK=false` or `QUEUE_PREFORK_HORIZON=false` turns off one mode. They're ordinary config settings, read before Laravel boots the way Laravel resolves them (the cached config, else the environment and `.env`); a runtime switch and per-host off files turn it off without a re-cache.
- **Commands:** `queue-prefork:doctor`, `queue-prefork:status`, `queue-prefork:switch` and `queue-prefork:retire`.
- Developed as `horizon-prefork` before the first release, which only covered Horizon.

[1.4.1]: https://github.com/tevkert/queue-prefork/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/tevkert/queue-prefork/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/tevkert/queue-prefork/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/tevkert/queue-prefork/compare/v1.1.2...v1.2.0
[1.1.2]: https://github.com/tevkert/queue-prefork/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/tevkert/queue-prefork/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/tevkert/queue-prefork/compare/v1.0.5...v1.1.0
[1.0.5]: https://github.com/tevkert/queue-prefork/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/tevkert/queue-prefork/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/tevkert/queue-prefork/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/tevkert/queue-prefork/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/tevkert/queue-prefork/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/tevkert/queue-prefork/releases/tag/v1.0.0
