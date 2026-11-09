<?php
/*
 * webtrees - cronjob (custom module)
 *
 * Copyright (C) 2026 Bernd Schwendinger
 *
 * webtrees: online genealogy application
 * Copyright (C) 2026 webtrees development team.
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace Schwendinger\Webtrees\Module\Cronjob\Services;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Webtrees;
use Schwendinger\Webtrees\Module\Cronjob\CronjobUtils;
use Schwendinger\Webtrees\Module\Cronjob\CronjobModule;
use Throwable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function function_exists;
use function implode;
use function ini_get;
use function in_array;
use function is_string;
use function json_encode;
use function microtime;
use function sprintf;
use function strpos;
use function substr;
use function touch;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The once-a-minute trigger. Cheap when nothing is due (a few ms):
 *
 *   guard -> offline gate (in tick.php, before this) -> boot
 *   -> module enabled? -> tables exist? -> flock
 *   -> mark stuck runs -> run due jobs sequentially -> trim history
 *
 * Exit codes: 0 = tick ran (job failures are recorded in the DB),
 * 1 = environment problem or (with --strict) at least one job failed.
 */
final class TickCommand extends Command {

    /**
     * Wall-clock budget for the event drain (§16, F1): a saturated queue must
     * not starve the rest of the tick (or hold the tick lock past the next
     * minute). Remaining events stay pending for the next tick.
     */
    private const DRAIN_BUDGET_SECONDS = 60;

    protected function configure(): void {
        $this->setName('cron:tick')
            ->setDescription('Run the due jobs of the webtrees cronjob module')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show due jobs and their argv without executing')
            ->addOption('job', null, InputOption::VALUE_REQUIRED, 'Run a specific job by name, immediately (manual trigger)')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit with code 1 if any job failed')
            ->addOption('full-output', null, InputOption::VALUE_NONE, 'Echo the full job output to stdout (default: summary lines only - job output may contain personal data and must not leak into world-readable log files)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $dry_run      = (bool) $input->getOption('dry-run');
        $job_name     = $input->getOption('job');
        $strict       = (bool) $input->getOption('strict');
        $full_output  = (bool) $input->getOption('full-output');

        // proc_open may be disabled (shared hosting) - fail clearly.
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!function_exists('proc_open') || in_array('proc_open', $disabled, true)) {
            $output->writeln('<error>proc_open() is not available - the tick cannot run jobs.</error>');

            return 1;
        }

        // Kill switch: the module can be disabled from the admin UI.
        $status = DB::table('module')->where('module_name', '=', CronjobUtils::MODULE_NAME)->value('status');
        if ($status !== 'enabled') {
            $output->writeln('module disabled - nothing to do');

            return 0;
        }

        // The tables are created by the module's boot() on the first HTTP request.
        if (!JobRepository::isMigrated()) {
            $output->writeln('cronjob tables missing - open webtrees once so the module can create them');

            return 0;
        }

        $lock = CronjobCli::acquireTickLock();
        if ($lock === null) {
            $output->writeln('another tick is already running - skipped');

            return 0;
        }

        try {
            $now = JobRepository::now();
            JobRepository::markStuckRuns($now);

            // Sync externally-offered jobs into cj_job (insert-if-missing,
            // keyed <module>:<name>) and the event/command inventories
            // (catalogs). Skipped under --dry-run so a dry run has no side
            // effects on the registries.
            if (!$dry_run) {
                JobDiscovery::syncDiscoveredJobs();
                $event_sync = null;
                try {
                    $event_sync = EventCatalogService::syncCatalog($now);
                } catch (Throwable $exception) {
                    $output->writeln('<error>event catalog sync failed: ' . $exception->getMessage() . '</error>');
                    CronjobModule::log()->error($exception->getMessage(), 'EventCatalogSync');
                }
                $cmd_sync = null;
                try {
                    $cmd_sync = CommandCatalogService::syncCatalog($now);
                } catch (Throwable $exception) {
                    $output->writeln('<error>command catalog sync failed: ' . $exception->getMessage() . '</error>');
                    CronjobModule::log()->error($exception->getMessage(), 'CommandCatalogSync');
                }

                if ($output->isVerbose()) {
                    $stats = RouteEventService::collectStats();
                    if ($event_sync !== null) {
                        $output->writeln(sprintf(
                            '  event catalog: %d upserted (%d deleted), route map: %d routes → %d mapped [%s]',
                            $event_sync['upserted'], $event_sync['deleted'],
                            $stats['routes'], $stats['mapped'], $stats['source']
                        ));
                    }
                    if ($stats['error'] !== null) {
                        $output->writeln('  route map error: ' . $stats['error']);
                    }
                    if ($cmd_sync !== null) {
                        $output->writeln(sprintf(
                            '  command catalog: %d upserted (%d deleted)',
                            $cmd_sync['upserted'], $cmd_sync['deleted']
                        ));
                    }
                    if ($output->isVeryVerbose()) {
                        foreach (RouteEventService::map() as $handler => $entry) {
                            $output->writeln(sprintf(
                                '    %s  ←  %s  (%s)',
                                $entry['event'], $handler, $entry['path']
                            ));
                        }
                    }
                }

                // Self-heal: re-schedule enabled time jobs whose next_run_at
                // is NULL (e.g. after a restore with the cron library
                // missing) - see JobRepository::repairStrandedSchedules().
                try {
                    $repaired = JobRepository::repairStrandedSchedules($now);
                    if ($repaired > 0) {
                        $output->writeln('repaired next_run_at for ' . $repaired . ' stranded job(s)');
                    }
                } catch (Throwable $exception) {
                    $output->writeln('<error>schedule self-heal failed: ' . $exception->getMessage() . '</error>');
                    CronjobModule::log()->error($exception->getMessage(), 'SelfHeal');
                }

                // Module guard: cache module statuses for the run loop.
                $module_status = $this->cacheModuleStatuses();

                // Self-heal: auto-disable jobs whose source module was removed.
                try {
                    $disabled = self::disableOrphanedJobs($module_status, $now);
                    if ($disabled > 0) {
                        $output->writeln("auto-disabled {$disabled} job(s) from removed module(s)");
                    }
                } catch (Throwable $exception) {
                    $output->writeln('<error>orphaned-job self-heal failed: ' . $exception->getMessage() . '</error>');
                    CronjobModule::log()->error($exception->getMessage(), 'OrphanedJobs');
                }
            }

            $failures = 0;

            if (is_string($job_name) && trim($job_name) !== '') {
                // Manual single-job trigger (--job): run just that job.
                $job = JobRepository::findByName(trim($job_name));
                if ($job === null) {
                    $output->writeln('<error>job not found: ' . trim($job_name) . '</error>');

                    return 1;
                }
                $output->writeln('job ' . $job->name . ':');
                $result = $this->runOneJob($job, 'manual', $input, $output);
                $failures += $result['ok'] ? 0 : 1;
            } else {
                // Module status cache (empty if dry-run – guard is a no-op then).
                $module_status = $dry_run ? [] : $this->cacheModuleStatuses();

                // Scheduled tick: due time-based jobs, then the event queue.
                $jobs = JobRepository::dueJobs($now);
                if ($jobs === []) {
                    $output->writeln('no time-based jobs due');
                }
                foreach ($jobs as $job) {
                    if (!self::moduleIsAvailable($job->name, $module_status)) {
                        $output->writeln(sprintf('job %s: skipped (source module not available)', $job->name));
                        continue;
                    }
                    $output->writeln('job ' . $job->name . ':');
                    $result = $this->runOneJob($job, 'schedule', $input, $output);
                    $failures += $result['ok'] ? 0 : 1;
                }

                // Run-once: enabled jobs with a cronjob:run-once trigger execute
                // exactly once (the trigger is removed after the run, regardless
                // of success or failure). No event push needed – the tick detects
                // them directly.
                $run_once_jobs = JobRepository::runOncePendingJobs();
                foreach ($run_once_jobs as $job) {
                    if (!self::moduleIsAvailable($job->name, $module_status)) {
                        $output->writeln(sprintf('job %s: skipped (source module not available)', $job->name));
                        continue;
                    }
                    $output->writeln('job ' . $job->name . ':');
                    $result = $this->runOneJob($job, 'run-once', $input, $output);
                    $failures += $result['ok'] ? 0 : 1;
                    if (!$dry_run) {
                        self::cleanupRunOnce($job);
                    }
                }

                $failures += $this->drainEvents($input, $output, $module_status);
            }

            if (!$dry_run) {
                JobRepository::trimHistory(JobRepository::now());
                EventQueue::purge(JobRepository::now());

                // Last-tick marker (mtime): a uniform signal for both trigger
                // types (the watch daemon runs the same tick.php child). Also
                // touched by manual --job runs - it marks "the tick machinery
                // executed", read via CronjobService::lastTick().
                @touch(DataFiles::path('tick.last'));
            }

            return ($strict && $failures > 0) ? 1 : 0;
        } finally {
            CronjobCli::releaseTickLock($lock);
        }
    }

    /**
     * Run one job (shared by the time-based loop and the event queue):
     * definition check, dry-run, execution, history, failure notification.
     *
     * $trigger_detail names what fired the run (§13): for schedule runs the
     * due cron expression(s) - derived from the triggers, defaulting to ''
     * when nothing can be determined (e.g. a "run now" queue).
     *
     * For event runs, $event_payload (the decoded cj_event payload) reaches
     * the child process via the environment (see below) - never the argv.
     *
     * @param array<string, mixed> $event_payload
     *
     * @return array{run_id: int, ok: bool}
     */
    private function runOneJob(object $job, string $trigger, InputInterface $input, OutputInterface $output, string $trigger_detail = '', array $event_payload = []): array {
        $dry_run     = (bool) $input->getOption('dry-run');
        $full_output = (bool) $input->getOption('full-output');

        $triggers = JobRepository::jobTriggers((int) $job->id);

        if ($trigger === 'schedule' && $trigger_detail === '') {
            // Which cron(s) were due since the previous run (anchor: last
            // run, or the job creation for never-run jobs)?
            $anchor = (string) ($job->last_run_at ?? $job->created_at);
            $trigger_detail = implode(' + ', TriggerService::dueTriggerDetails(
                array_values(array_filter(
                    $triggers,
                    static fn (array $t): bool => $t['type'] === TriggerService::TRIGGER_TIME
                )),
                $anchor,
                JobRepository::now()
            ));
        }

        $built = JobRunner::buildArgv((array) $job, Webtrees::ROOT_DIR);
        if ($built['error'] !== '') {
            $output->writeln('  <error>invalid job definition: ' . $built['error'] . '</error>');
            // Move the schedule forward so a broken job does not re-trigger
            // every minute; a broken definition is a failure to report.
            JobRepository::updateJobAfterRun($job, $triggers, JobRepository::now(), JobRepository::STATUS_ERROR, -1);
            NotifyService::notifyJobFailed($job, JobRepository::STATUS_ERROR, -1, 0, '', JobRepository::now());

            return ['run_id' => 0, 'ok' => false];
        }

        // Event runs hand the event to the child process via the environment
        // (the argv tokens are strictly validated and carry no JSON).
        // CRONJOB_EVENT doubles as the "this is an event run" marker; the
        // payload variable is only set when the event actually carried one.
        $env = [];
        if ($trigger === 'event') {
            $env = ['CRONJOB_EVENT' => $trigger_detail];
            if ($event_payload !== []) {
                $env['CRONJOB_EVENT_PAYLOAD'] = json_encode($event_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
            }
        }

        if ($dry_run) {
            $output->writeln('  dry-run: ' . implode(' ', $built['argv']));
            foreach ($env as $key => $value) {
                $output->writeln("  dry-run env: {$key}={$value}");
            }

            return ['run_id' => 0, 'ok' => true];
        }

        $started_at  = JobRepository::now();
        $run_id      = JobRepository::startRun((int) $job->id, $trigger, $started_at, $trigger_detail);
        $start_micro = microtime(true);

        $result = JobRunner::run($built['argv'], (int) $job->timeout_sec, JobRunner::cwdFor((array) $job, Webtrees::ROOT_DIR), $env);

        $duration_ms = (int) round((microtime(true) - $start_micro) * 1000);
        $status      = $result['timed_out']
            ? JobRepository::STATUS_TIMEOUT
            : ($result['exit'] === 0 ? JobRepository::STATUS_OK : JobRepository::STATUS_ERROR);

        $done = JobRepository::now();
        JobRepository::finishRun($run_id, $status, $result['exit'], $duration_ms, $result['output'], $done);
        JobRepository::updateJobAfterRun($job, $triggers, $done, $status, $result['exit']);

        if ($full_output && $result['output'] !== '') {
            foreach (explode("\n", trim($result['output'])) as $line) {
                $output->writeln('    ' . $line);
            }
        }
        $output->writeln(sprintf('  %s (exit %d, %d ms)', $status, $result['exit'], $duration_ms));

        if ($status !== JobRepository::STATUS_OK) {
            NotifyService::notifyJobFailed($job, $status, $result['exit'], $duration_ms, $result['output'], $started_at);

            return ['run_id' => $run_id, 'ok' => false];
        }

        return ['run_id' => $run_id, 'ok' => true];
    }

    /**
     * Drain the event queue: for each pending event (coalesced - at most one
     * per event name, see EventQueue::pendingCoalesced()) run its matching
     * event-triggered jobs once, then mark the event handled (consumed) and
     * drop the name's superseded duplicates. Events with no matching job are
     * discarded so the queue does not grow. The drain stops after its wall-
     * clock budget (§16, F1): a saturated queue must not starve the rest of
     * the tick - the remaining events stay pending for the next tick (this is
     * NOT a failure for --strict).
     *
     * @return int number of failed runs
     */
    private function drainEvents(InputInterface $input, OutputInterface $output, array $module_status = []): int {
        $dry_run  = (bool) $input->getOption('dry-run');
        $verbose  = $output->isVerbose();
        $failures = 0;
        $started  = microtime(true);
        $event_count = 0;
        $fired_count = 0;

        foreach (EventQueue::pendingCoalesced() as $event) {
            if (microtime(true) - $started >= self::DRAIN_BUDGET_SECONDS) {
                $output->writeln('event drain budget (' . self::DRAIN_BUDGET_SECONDS . ' s) reached - remaining events stay pending for the next tick');

                break;
            }

            $event_count++;
            $name    = (string) $event->event_name;

            // Reserved trigger name – handled by the run-once scan, not the event drain.
            if ($name === 'cronjob:run-once') {
                if (!$dry_run) {
                    EventQueue::markHandled((int) $event->id, 0);
                }
                continue;
            }

            $payload = EventQueue::decodePayload($event);
            $matched = JobRepository::jobsForEvent($name);

            if ($verbose) {
                $output->writeln('event ' . $name . ($matched === [] ? ': no matching job - discarded' : ':'));
                if ($output->isVeryVerbose() && $payload !== []) {
                    $output->writeln('  payload: ' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                }
            }

            $run_id = 0;
            foreach ($matched as $job) {
                if (!self::moduleIsAvailable($job->name, $module_status)) {
                    continue;
                }
                $fired_count++;
                if ($verbose) {
                    $output->writeln('  job ' . $job->name . ':');
                }
                $result = $this->runOneJob($job, 'event', $input, $output, $name, $payload);
                if ($run_id === 0 && $result['run_id'] !== 0) {
                    $run_id = $result['run_id'];
                }
                // Many-to-many audit: every consuming run is linked to the
                // event (handled_run_id only stores the first one).
                if (!$dry_run && $result['run_id'] !== 0) {
                    EventQueue::recordRun((int) $event->id, $result['run_id']);
                }
                $failures += $result['ok'] ? 0 : 1;
            }

            if (!$dry_run) {
                EventQueue::markHandled((int) $event->id, $run_id);
                EventQueue::forgetSuperseded($name, (int) $event->id);
            }
        }

        if ($event_count > 0) {
            if (!$verbose) {
                $output->writeln(sprintf('  event drain: %d events, %d jobs fired', $event_count, $fired_count));
            }
        }

        return $failures;
    }

    /**
     * Post-run cleanup for the cronjob:run-once event: remove the run-once
     * trigger, and disable the job if no other triggers remain.
     */
    private static function cleanupRunOnce(object $job): void {
        $job_id  = (int) $job->id;
        $removed = JobRepository::removeRunOnceTrigger($job_id);
        if ($removed === 0) {
            return;
        }
        $remaining = JobRepository::countTriggers($job_id);
        if ($remaining === 0) {
            JobRepository::disableJob($job_id, JobRepository::now());
            CronjobModule::log()->debug(
                "Job {$job->name}: run-once trigger removed, job disabled (no triggers left)",
                'RunOnce'
            );
        } else {
            CronjobModule::log()->debug(
                "Job {$job->name}: run-once trigger removed ({$remaining} trigger(s) remain)",
                'RunOnce'
            );
        }
    }

    /**
     * Cache all module statuses for the tick run (one query, O(1) per job).
     *
     * @return array<string, bool> module_name (with _ wrappers) => is_enabled
     */
    private function cacheModuleStatuses(): array {
        return CronjobUtils::moduleStatusMap();
    }

    /**
     * Whether the source module of a job is available (exists and enabled).
     * Jobs without a ":" in the name are hand-made and always available.
     *
     * @param array<string, bool> $module_status
     */
    private static function moduleIsAvailable(string $job_name, array $module_status): bool {
        if ($module_status === []) {
            return true; // dry-run or no cache – guard is a no-op
        }
        $colon = strpos($job_name, ':');
        if ($colon === false) {
            return true;
        }
        $module_name = '_' . substr($job_name, 0, $colon) . '_';

        return $module_status[$module_name] ?? false;
    }

    /**
     * Self-heal: auto-disable enabled jobs whose source module no longer
     * exists in the module table (module was removed). Disabled modules
     * are NOT auto-disabled (the module might be re-enabled).
     *
     * @param array<string, bool> $module_status
     *
     * @return int number of auto-disabled jobs
     */
    private static function disableOrphanedJobs(array $module_status, string $now): int {
        return JobRepository::disableOrphanedJobs($module_status, $now);
    }
}
