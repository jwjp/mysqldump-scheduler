<?php

declare(strict_types=1);

namespace MySQLDumpScheduler;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

class Scheduler
{
    private const RECOVERY_SQL = 'SELECT CONCAT_WS(CHAR(31), @@version, @@server_uuid, @@log_bin, @@gtid_executed)';

    private ProcessRunner $runner;
    private BackupStorage $storage;
    private Closure $notifier;
    private mixed $log = null;
    private array $manifest = [];

    public function __construct(private readonly Config $config, ?ProcessRunner $runner = null,
        ?BackupStorage $storage = null, ?callable $notifier = null)
    {
        $this->runner = $runner ?? new ProcessRunner();
        $this->storage = $storage ?? new BackupStorage($config->rootPath);
        $this->notifier = Closure::fromCallable($notifier ?? new SlackNotifier($config->settings));
    }

    public function run(): int
    {
        $lock = null;
        $started = microtime(true);
        try {
            $lock = $this->acquireLock();
            if ($lock === null) {
                return 3;
            }
            $this->openLog();
            $this->ensureFreeSpace();
            $runPath = $this->storage->begin();
            $compress = $this->config->settings['compress'];
            $encrypt = $this->config->settings['encrypt'];
            $suffix = ($compress ? '.gz' : '') . ($encrypt ? '.enc' : '');
            $this->manifest = [
                'schema' => 1,
                'runId' => basename($runPath),
                'startedAt' => date(DATE_ATOM),
                'completedAt' => null,
                'status' => 'running',
                'jobs' => [],
            ];
            foreach ($this->config->jobs as $index => $job) {
                $this->manifest['jobs'][] = [
                    'source' => $job['source'],
                    'database' => $job['database'],
                    'filename' => sprintf('dump-%03d-%s-%s.sql%s', $index + 1, $job['source'], $job['database'], $suffix),
                    'dump' => 'pending',
                    'archive' => 'pending',
                    'restore' => $this->config->settings['restore-enabled'] ? 'pending' : 'disabled',
                    'drill' => $this->config->settings['restore-drill'] ? 'pending' : 'disabled',
                ];
            }
            $this->storage->saveManifest($this->manifest);
            $this->writeLog('info', 'Backup started: ' . $this->manifest['runId']);
            $notificationsOk = $this->notify('MySQL backup started: ' . $this->manifest['runId']);

            if ($this->config->settings['restore-enabled'] || $this->config->settings['restore-drill']) {
                $this->verifyRestoreServers();
            }
            $this->recordRecoveryPoints();
            $this->storage->saveManifest($this->manifest);
            foreach ($this->config->jobs as $index => $job) {
                $this->dump($index, $job);
                $this->storage->saveManifest($this->manifest);
            }
            $this->evaluateAnomalies();
            $this->storage->saveManifest($this->manifest);
            if ($this->config->settings['restore-enabled']) {
                foreach ($this->config->jobs as $index => $job) {
                    if ($this->manifest['jobs'][$index]['archive'] !== 'success' || $this->manifest['jobs'][$index]['anomaly'] === 'failed') {
                        $this->manifest['jobs'][$index]['restore'] = 'skipped';
                        continue;
                    }
                    $this->restore($index);
                    $this->storage->saveManifest($this->manifest);
                }
            }
            if ($this->config->settings['restore-drill']) {
                foreach ($this->config->jobs as $index => $job) {
                    if ($this->manifest['jobs'][$index]['archive'] !== 'success' || $this->manifest['jobs'][$index]['anomaly'] === 'failed') {
                        $this->manifest['jobs'][$index]['drill'] = 'skipped';
                        continue;
                    }
                    $this->drillJob($index);
                    $this->storage->saveManifest($this->manifest);
                }
            }

            $mirrorDir = $this->config->settings['mirror-directory'];
            $mirrorOk = $this->mirrorSuccessfulRun($mirrorDir, $started);
            $dataOk = $this->jobsSucceeded() && $mirrorOk;
            if ($dataOk) {
                try {
                    $this->storage->prune($this->config->settings['retention-days']);
                    $this->manifest['retention'] = 'success';
                } catch (Throwable $error) {
                    $dataOk = false;
                    $this->manifest['retention'] = 'failed';
                    $this->manifest['error'] = $this->redact($error->getMessage());
                    $this->writeLog('error', 'Retention failed: ' . $error->getMessage());
                }
            } else {
                $this->manifest['retention'] = 'skipped';
            }
            $elapsed = (int) (microtime(true) - $started);
            $message = $this->summary($dataOk, $elapsed);
            $finalNotificationOk = $this->notify($message);
            $notifyOk = $notificationsOk && $finalNotificationOk;
            $this->manifest['notifications'] = $notifyOk ? 'success' : 'failed';
            $this->manifest['status'] = $dataOk ? 'success' : 'failed';
            $this->manifest['completedAt'] = date(DATE_ATOM);
            $this->manifest['elapsedSeconds'] = $elapsed;
            if (($this->manifest['mirror'] ?? '') === 'success') {
                try {
                    $this->storage->replaceMirrorManifest($mirrorDir, $this->manifest);
                } catch (Throwable $error) {
                    $dataOk = false;
                    $this->manifest['mirror'] = 'failed';
                    $this->manifest['status'] = 'failed';
                    $this->manifest['error'] = $this->redact($error->getMessage());
                    $this->writeLog('error', 'Mirror manifest update failed: ' . $error->getMessage());
                }
            }
            $this->storage->saveManifest($this->manifest);
            $this->writeLog($dataOk ? 'info' : 'error', $this->summary($dataOk, $elapsed));
            if ($dataOk && !$notifyOk) {
                return 4;
            }
            return $dataOk ? 0 : 1;
        } catch (Throwable $error) {
            $message = $this->redact($error->getMessage());
            if ($this->manifest !== []) {
                $this->manifest['status'] = 'failed';
                $this->manifest['completedAt'] = date(DATE_ATOM);
                $this->manifest['error'] = $message;
                try {
                    $this->storage->saveManifest($this->manifest);
                } catch (Throwable) {
                    fwrite(STDERR, "Cannot persist the failed run manifest.\n");
                }
            }
            fwrite(STDERR, 'Backup failed: ' . $message . PHP_EOL);
            try {
                $this->writeLog('error', $message);
                $this->notify('MySQL backup failed: ' . $message);
            } catch (Throwable) {
                // The process exit code and stderr remain available if logging also failed.
            }
            return 1;
        } finally {
            $this->release($lock);
        }
    }

    public function probe(): int
    {
        $lock = null;
        try {
            $lock = $this->acquireLock();
            if ($lock === null) {
                return 3;
            }
            $this->openLog();
            $failures = 0;
            $targets = [];
            foreach ($this->config->jobs as $job) {
                $targets[$job['source']] ??= $job['connection'];
            }
            if ($this->config->settings['restore-enabled'] || $this->config->settings['restore-drill']) {
                $targets['restore'] = $this->localConnection();
            }
            foreach ($targets as $name => $connection) {
                try {
                    $version = $this->serverVersion($connection);
                    $this->writeLog('info', 'Probe ok ' . $name . ' ' . $connection['host'] . ':' . $connection['port'] . ' ' . $version);
                } catch (Throwable $error) {
                    $failures++;
                    $message = $this->redact($error->getMessage());
                    $this->writeLog('error', 'Probe failed for ' . $name . ': ' . $message);
                    fwrite(STDERR, 'fail ' . $name . ' ' . $connection['host'] . ':' . $connection['port'] . ' ' . $message . PHP_EOL);
                }
            }
            if ($failures === 0 && ($this->config->settings['restore-enabled'] || $this->config->settings['restore-drill'])) {
                try {
                    $this->verifyRestoreServers();
                    $this->writeLog('info', 'Probe restore target is a different MySQL server.');
                } catch (Throwable $error) {
                    $failures++;
                    $message = $this->redact($error->getMessage());
                    $this->writeLog('error', $message);
                    fwrite(STDERR, 'fail restore-identity ' . $message . PHP_EOL);
                }
            }
            if ($failures > 0) {
                $this->notify('MySQL probe failed: ' . $failures . ' check(s).');
                return 1;
            }
            $this->writeLog('info', 'Probe succeeded.');
            return 0;
        } catch (Throwable $error) {
            $message = $this->redact($error->getMessage());
            fwrite(STDERR, 'Probe failed: ' . $message . PHP_EOL);
            try {
                $this->writeLog('error', $message);
            } catch (Throwable) {
            }
            return 1;
        } finally {
            $this->release($lock);
        }
    }

    /** Read-only. Does not take the lock or create a log. Pages Slack when the newest attempt failed or is unusable, or when a success is missing or stale. A run still marked running is left alone. */
    public function health(): int
    {
        $limit = $this->config->settings['health-max-age-hours'];
        $rows = $this->storage->summaries();
        $newest = $rows[0] ?? null;
        $latest = null;
        foreach ($rows as $row) {
            if ($row['status'] === 'success' && is_string($row['completedAt']) && $row['completedAt'] !== '') {
                $latest = $row;
                break;
            }
        }
        if (is_array($newest) && $newest['status'] !== 'success' && $newest['status'] !== 'running') {
            $note = $latest === null ? '' : ' Last success: ' . $latest['runId'] . '.';
            if ($newest['status'] === 'failed') {
                return $this->reportUnhealthy('Health: the newest backup ' . $newest['runId'] . ' failed.' . $note . "\n");
            }
            return $this->reportUnhealthy('Health: the newest backup ' . $newest['runId'] . ' is ' . $newest['status'] . '.' . $note . "\n");
        }
        if ($latest === null) {
            return $this->reportUnhealthy('Health: no successful backup is recorded. Limit ' . $limit . "h.\n");
        }
        $completed = DateTimeImmutable::createFromFormat(DATE_ATOM, $latest['completedAt']);
        if ($completed === false) {
            return $this->reportUnhealthy("Health: the newest successful backup has an unreadable completion time.\n");
        }
        $hours = ((new DateTimeImmutable('now'))->getTimestamp() - $completed->getTimestamp()) / 3600;
        if ($hours > $limit) {
            return $this->reportUnhealthy(sprintf("Health: backup %s is stale (%.1f hours old, limit %d).\n", $latest['runId'], $hours, $limit));
        }
        echo sprintf("Health OK: %s completed %s (%.1f hours ago, limit %d).\n", $latest['runId'], $latest['completedAt'], max(0, $hours), $limit);
        return 0;
    }

    public function pruneMirror(): int
    {
        return $this->withLock(function (): int {
            $mirror = $this->config->settings['mirror-directory'];
            if ($mirror === '') {
                throw new RuntimeException('Pruning the mirror requires mirror-directory.');
            }
            $removed = $this->storage->pruneAt($mirror, $this->config->settings['retention-days']);
            $this->writeLog('info', 'Pruned the mirror; removed ' . $removed . ' run(s).');
            return 0;
        });
    }

    public function pruneFailed(): int
    {
        return $this->withLock(function (): int {
            $removed = $this->storage->pruneFailed($this->config->settings['retention-days']);
            $this->writeLog('info', 'Pruned failed backups; removed ' . $removed . ' run(s).');
            return 0;
        });
    }

    public function drill(): int
    {
        return $this->withLock(function (): int {
            if (!$this->config->settings['restore-enabled'] && !$this->config->settings['restore-drill']) {
                throw new RuntimeException('A scratch drill requires restore-drill or restore-enabled, with a loopback target and database allowlist.');
            }
            $runId = $this->newestSuccessfulRunId();
            $this->importRun($runId, true);
            $this->writeLog('info', 'Drilled archived run ' . $runId);
            return 0;
        });
    }

    public function restoreRun(string $runId): int
    {
        return $this->withLock(function () use ($runId): int {
            if (!$this->config->settings['restore-enabled']) {
                throw new RuntimeException('Restoring an archived run requires restore-enabled and the loopback allowlist.');
            }
            $this->importRun($runId, false);
            $this->writeLog('info', 'Restored archived run ' . $runId);
            return 0;
        });
    }

    private function withLock(callable $action): int
    {
        $lock = null;
        try {
            $lock = $this->acquireLock();
            if ($lock === null) {
                return 3;
            }
            $this->openLog();
            return $action();
        } catch (Throwable $error) {
            $message = $this->redact($error->getMessage());
            fwrite(STDERR, $message . PHP_EOL);
            try {
                $this->writeLog('error', $message);
            } catch (Throwable) {
            }
            return 1;
        } finally {
            $this->release($lock);
        }
    }

    private function mirrorSuccessfulRun(string $mirrorDir, float $started): bool
    {
        if (!$this->jobsSucceeded() || $mirrorDir === '') {
            $this->manifest['mirror'] = $mirrorDir === '' ? 'disabled' : 'skipped';
            return true;
        }
        try {
            $draft = $this->manifest;
            $draft['mirror'] = 'success';
            $draft['status'] = 'success';
            $draft['completedAt'] = date(DATE_ATOM);
            $draft['elapsedSeconds'] = (int) (microtime(true) - $started);
            $this->storage->mirrorRun($mirrorDir, $draft);
            $this->manifest['mirror'] = 'success';
            $this->writeLog('info', 'Mirrored ' . $this->manifest['runId']);
            return true;
        } catch (Throwable $error) {
            $this->manifest['mirror'] = 'failed';
            $this->manifest['error'] = $this->redact($error->getMessage());
            $this->writeLog('error', 'Mirror failed: ' . $error->getMessage());
            return false;
        }
    }

    private function reportUnhealthy(string $message): int
    {
        echo $message;
        fwrite(STDERR, $message);
        $this->notify(rtrim($message), false);
        return 5;
    }

    private function evaluateAnomalies(): void
    {
        $mode = $this->config->settings['anomaly-check'];
        if ($mode === 'off') {
            foreach ($this->manifest['jobs'] as $index => $job) {
                $this->manifest['jobs'][$index]['anomaly'] = 'disabled';
            }
            return;
        }
        $baselines = $this->storage->baselines($this->manifest['runId']);
        $percent = $this->config->settings['anomaly-min-percent'];
        foreach ($this->manifest['jobs'] as $index => $job) {
            if (($job['archive'] ?? '') !== 'success') {
                $this->manifest['jobs'][$index]['anomaly'] = 'skipped';
                continue;
            }
            $key = $job['source'] . "\0" . $job['database'];
            $reasons = isset($baselines[$key]) ? $this->shrinkReasons($job, $baselines[$key], $percent) : [];
            if ($reasons === []) {
                $this->manifest['jobs'][$index]['anomaly'] = 'ok';
                continue;
            }
            $detail = implode('; ', $reasons);
            if ($mode === 'warn') {
                $this->manifest['jobs'][$index]['anomaly'] = 'warn';
                $this->manifest['jobs'][$index]['anomalyDetail'] = $detail;
                $this->writeLog('warning', $job['filename'] . ': ' . $detail);
                continue;
            }
            $this->manifest['jobs'][$index]['anomaly'] = 'failed';
            $this->manifest['jobs'][$index]['error'] = $detail;
            $this->writeLog('error', $job['filename'] . ': ' . $detail);
        }
    }

    /** @param array{filename: string, tableCount: ?int, bytes: ?int} $previous */
    private function shrinkReasons(array $job, array $previous, int $percent): array
    {
        $reasons = [];
        $newCount = $job['tableCount'] ?? null;
        $oldCount = $previous['tableCount'];
        if (is_int($newCount) && is_int($oldCount)) {
            $minimum = $this->minimumShare($oldCount, $percent);
            if ($newCount < $minimum) {
                $reasons[] = 'base tables dropped from ' . $oldCount . ' to ' . $newCount . ' (minimum ' . $minimum . ')';
            }
        }
        $newBytes = $job['bytes'] ?? null;
        $oldBytes = $previous['bytes'];
        $suffix = $this->storedSuffix((string) ($job['filename'] ?? ''));
        if (is_int($newBytes) && is_int($oldBytes) && $suffix !== '' && $suffix === $this->storedSuffix($previous['filename'])) {
            $minimum = $this->minimumShare($oldBytes, $percent);
            if ($newBytes < $minimum) {
                $reasons[] = 'archived bytes dropped from ' . $oldBytes . ' to ' . $newBytes . ' (minimum ' . $minimum . ')';
            }
        }
        return $reasons;
    }

    /** Smallest new value that still satisfies the configured percent. Exactly that ratio passes. */
    private function minimumShare(int $previous, int $percent): int
    {
        return intdiv($previous * $percent + 99, 100);
    }

    private function storedSuffix(string $filename): string
    {
        $position = strpos($filename, '.sql');
        if ($position === false) {
            return '';
        }
        $suffix = substr($filename, $position);
        return in_array($suffix, ['.sql', '.sql.gz', '.sql.enc', '.sql.gz.enc'], true) ? $suffix : '';
    }

    private function dump(int $index, array $job): void
    {
        $result = &$this->manifest['jobs'][$index];
        $phase = 'dump';
        $started = microtime(true);
        try {
            $this->preflight($job);
            $result['tableCount'] = $this->schemaCount($job['connection'], $job['database'], $job['ignoreTables']);
            if ($this->config->settings['compress']) {
                $partial = $this->storage->compressedPartial($result['filename']);
                $this->checkResult($this->runner->run($this->dumpArguments($job, null, false), $job['connection'], null,
                    $this->config->settings['process-timeout'], $partial));
            } else {
                $this->checkResult($this->runner->run($this->dumpArguments($job, $this->storage->dumpPartial($result['filename']), false),
                    $job['connection'], null, $this->config->settings['process-timeout']));
            }
            $result['dump'] = 'success';
            $result['dumpSeconds'] = (int) (microtime(true) - $started);
            $phase = 'archive';
            $archiveStarted = microtime(true);
            $path = $this->storage->publish($result['filename'], $this->encryptionKey());
            $bytes = filesize($path);
            if ($bytes === false) {
                throw new RuntimeException('Cannot read the archived dump size.');
            }
            $result['bytes'] = $bytes;
            $result['sha256'] = $this->fingerprint($path);
            $result['archiveSeconds'] = (int) (microtime(true) - $archiveStarted);
            $result['archive'] = 'success';
            $this->writeLog('info', 'Archived ' . $result['filename'] . ' (' . $bytes . ' bytes, sha256=' . $result['sha256'] . ')');
        } catch (Throwable $error) {
            $result[$phase] = 'failed';
            if ($phase === 'dump') {
                $result['archive'] = 'skipped';
            }
            $result['error'] = $this->redact($error->getMessage());
            $this->writeLog('error', $phase . ' failed for ' . $result['filename'] . ': ' . $error->getMessage());
        }
    }

    private function dumpArguments(array $job, ?string $resultFile, bool $preflight): array
    {
        $arguments = [$this->config->settings['mysqldump-binary'],
            '--set-gtid-purged=OFF', '--databases', '--add-drop-database', '--single-transaction',
            '--quick', '--routines', '--events', '--triggers', '--hex-blob', '--no-tablespaces',
            '--column-statistics=0'];
        if ($preflight) {
            $arguments[] = '--no-data';
        }
        if ($resultFile !== null) {
            $arguments[] = '--result-file=' . $resultFile;
        }
        foreach ($job['ignoreTables'] as $table) {
            $arguments[] = '--ignore-table=' . $job['database'] . '.' . $table;
        }
        $arguments[] = $job['database'];
        return $arguments;
    }

    private function preflight(array $job): void
    {
        if (!$this->config->settings['preflight']) {
            return;
        }
        $temporary = $this->storage->preflightFile();
        try {
            $this->checkResult($this->runner->run($this->dumpArguments($job, $temporary, true), $job['connection'], null,
                $this->config->settings['process-timeout']));
            clearstatcache(true, $temporary);
            if (is_link($temporary) || !is_file($temporary) || filesize($temporary) === 0) {
                throw new RuntimeException('The privilege preflight dump is missing or empty.');
            }
        } finally {
            clearstatcache(true, $temporary);
            if (is_link($temporary)) {
                throw new RuntimeException('Refusing a linked preflight dump.');
            }
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException('Cannot remove the preflight dump.');
            }
        }
    }

    private function restore(int $index): void
    {
        $result = &$this->manifest['jobs'][$index];
        $started = microtime(true);
        try {
            $this->importReal($result, $this->config->jobs[$index]);
            $result['restore'] = 'success';
            $result['restoreSeconds'] = (int) (microtime(true) - $started);
            $this->writeLog('info', 'Restored ' . $result['filename']);
        } catch (Throwable $error) {
            $result['restore'] = 'failed';
            $result['error'] = $this->redact($error->getMessage());
            $this->writeLog('error', 'Restore failed for ' . $result['filename'] . ': ' . $error->getMessage());
        }
    }

    private function drillJob(int $index): void
    {
        $result = &$this->manifest['jobs'][$index];
        $started = microtime(true);
        try {
            $this->importScratch($result, $this->config->jobs[$index]);
            $result['drill'] = 'success';
            $result['drillSeconds'] = (int) (microtime(true) - $started);
            $this->writeLog('info', 'Drilled ' . $result['filename']);
        } catch (Throwable $error) {
            $result['drill'] = 'failed';
            $result['error'] = $this->redact($error->getMessage());
            $this->writeLog('error', 'Drill failed for ' . $result['filename'] . ': ' . $error->getMessage());
        }
    }

    private function importRun(string $runId, bool $scratch): void
    {
        $manifest = $this->storage->openRun($runId);
        if (($manifest['status'] ?? null) !== 'success') {
            throw new RuntimeException('Only a successful backup run can be restored.');
        }
        $this->storage->assertNoPartials();
        $selected = $this->selectedJobs($manifest);
        $connections = [];
        foreach ($selected as $item) {
            $connections[$item['configured']['source']] ??= $item['configured']['connection'];
            $filename = (string) ($item['archived']['filename'] ?? '');
            if (($item['archived']['dump'] ?? '') !== 'success' || ($item['archived']['archive'] ?? '') !== 'success') {
                throw new RuntimeException('The archived run has an incomplete database dump.');
            }
            $this->requireChecksum($this->storage->path($filename), (string) ($item['archived']['sha256'] ?? ''));
        }
        $this->verifyIdentity($connections, $manifest);
        foreach ($selected as $item) {
            if ($scratch) {
                $this->importScratch($item['archived'], $item['configured']);
            } else {
                $this->importReal($item['archived'], $item['configured']);
            }
        }
    }

    /** @return list<array{archived: array, configured: array}> */
    private function selectedJobs(array $manifest): array
    {
        $jobs = $manifest['jobs'] ?? null;
        if (!is_array($jobs)) {
            throw new RuntimeException('The archived run has no databases.');
        }
        $selected = [];
        foreach ($this->config->jobs as $configured) {
            foreach ($jobs as $archived) {
                if (!is_array($archived)) {
                    continue;
                }
                if (($archived['source'] ?? null) === $configured['source'] && ($archived['database'] ?? null) === $configured['database']) {
                    $selected[] = ['archived' => $archived, 'configured' => $configured];
                    continue 2;
                }
            }
            throw new RuntimeException('Archived run is missing database ' . $configured['source'] . '/' . $configured['database'] . '.');
        }
        if ($selected === []) {
            throw new RuntimeException('The archived run has no databases selected for restore.');
        }
        return $selected;
    }

    private function importReal(array $archived, array $configured): void
    {
        $this->assertAllowlisted($configured['database']);
        $filename = (string) ($archived['filename'] ?? '');
        $sql = null;
        try {
            $this->requireChecksum($this->storage->path($filename), (string) ($archived['sha256'] ?? ''));
            $sql = $this->storage->readableSql($filename, $this->encryptionKey());
            $this->checkResult($this->runner->run([$this->config->settings['mysql-binary'], '--binary-mode'],
                $this->localConnection(), $sql, $this->config->settings['process-timeout']));
        } finally {
            if (is_string($sql)) {
                $this->storage->releaseRead($sql);
            }
        }
    }

    private function importScratch(array $archived, array $configured): void
    {
        $database = $configured['database'];
        $scratch = $this->scratchName($database);
        $this->assertAllowlisted($database);
        $sql = null;
        $rewritten = null;
        $error = null;
        try {
            $filename = (string) ($archived['filename'] ?? '');
            $this->requireChecksum($this->storage->path($filename), (string) ($archived['sha256'] ?? ''));
            $sql = $this->storage->readableSql($filename, $this->encryptionKey());
            $rewritten = $this->rewriteDrill($sql, $database, $scratch);
            $this->checkResult($this->runner->run([$this->config->settings['mysql-binary'], '--binary-mode'],
                $this->localConnection(), $rewritten, $this->config->settings['process-timeout']));
            $expected = is_int($archived['tableCount'] ?? null)
                ? $archived['tableCount']
                : $this->schemaCount($configured['connection'], $database, $configured['ignoreTables']);
            if (is_int($expected)) {
                $actual = $this->schemaCount($this->localConnection(), $scratch, $configured['ignoreTables']);
                if (is_int($actual) && $actual !== $expected) {
                    throw new RuntimeException('Scratch restore has ' . $actual . ' base tables; the backup recorded ' . $expected . '.');
                }
            }
        } catch (Throwable $caught) {
            $error = $caught;
        } finally {
            if (is_string($sql)) {
                try {
                    $this->storage->releaseRead($sql);
                } catch (Throwable $cleanup) {
                    $error ??= $cleanup;
                }
            }
            if (is_string($rewritten)) {
                try {
                    $this->storage->releaseRead($rewritten);
                } catch (Throwable $cleanup) {
                    $error ??= $cleanup;
                }
            }
            try {
                $this->dropDatabase($scratch);
            } catch (Throwable $cleanup) {
                $error = $error === null
                    ? $cleanup
                    : new RuntimeException($error->getMessage() . ' Scratch cleanup failed: ' . $cleanup->getMessage(), 0, $error);
            }
        }
        if ($error !== null) {
            throw $error;
        }
    }

    private function rewriteDrill(string $source, string $database, string $scratch): string
    {
        $input = fopen($source, 'rb');
        $destination = $this->storage->temporarySql();
        $output = fopen($destination, 'wb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            $this->storage->releaseRead($destination);
            throw new RuntimeException('Cannot prepare the scratch drill.');
        }
        $bytes = 0;
        try {
            while (($line = fgets($input, 1048576)) !== false) {
                $rewritten = $this->rewriteDrillLine($line, $database, $scratch);
                if (fwrite($output, $rewritten) !== strlen($rewritten)) {
                    throw new RuntimeException('Cannot write the scratch drill.');
                }
                $bytes += strlen($rewritten);
            }
            if (!feof($input) || !fflush($output)) {
                throw new RuntimeException('Cannot write the scratch drill.');
            }
        } catch (Throwable $error) {
            fclose($input);
            fclose($output);
            $this->storage->releaseRead($destination);
            throw $error;
        }
        fclose($input);
        fclose($output);
        if ($bytes === 0) {
            $this->storage->releaseRead($destination);
            throw new RuntimeException('The scratch drill is empty.');
        }
        return $destination;
    }

    private function rewriteDrillLine(string $line, string $database, string $scratch): string
    {
        $trimmed = ltrim($line);
        if (!preg_match('/^(?:-- Current Database: |CREATE DATABASE\b|USE\s|DROP DATABASE IF EXISTS\b|\/\*!?\d*\s+DROP DATABASE IF EXISTS\b)/', $trimmed)) {
            return $line;
        }
        $quoted = '`' . str_replace('`', '``', $database) . '`';
        $replacement = '`' . str_replace('`', '``', $scratch) . '`';
        $line = str_replace($quoted, $replacement, $line);
        return (string) preg_replace('/(?<![A-Za-z0-9_$-])' . preg_quote($database, '/') . '(?![A-Za-z0-9_$-])/', $scratch, $line);
    }

    private function scratchName(string $database): string
    {
        $name = $database . '__drill';
        if (strlen($name) > 64 || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}$/D', $name)) {
            throw new RuntimeException('The scratch database name exceeds 64 characters.');
        }
        return $name;
    }

    private function dropDatabase(string $name): void
    {
        if (!str_ends_with($name, '__drill') || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_$-]{0,63}$/D', $name)) {
            throw new RuntimeException('Refusing to drop a database that is not a scratch drill.');
        }
        $sql = 'DROP DATABASE IF EXISTS `' . str_replace('`', '``', $name) . '`';
        $this->checkResult($this->runner->run([$this->config->settings['mysql-binary'], '--batch', '--skip-column-names',
            '--execute=' . $sql], $this->localConnection(), null, min(30, $this->config->settings['process-timeout'])));
    }

    private function recordRecoveryPoints(): void
    {
        $sources = [];
        foreach ($this->config->jobs as $job) {
            $sources[$job['source']] ??= $job['connection'];
        }
        $this->manifest['sources'] = [];
        foreach ($sources as $name => $connection) {
            $this->manifest['sources'][$name] = $this->recoveryPoint($name, $connection);
        }
    }

    private function recoveryPoint(string $name, array $connection): array
    {
        $point = [
            'version' => null,
            'serverUuid' => null,
            'logBin' => null,
            'gtidExecuted' => null,
            'binlogFile' => null,
            'binlogPosition' => null,
        ];
        try {
            $result = $this->runner->run([$this->config->settings['mysql-binary'], '--batch', '--skip-column-names',
                '--execute=' . self::RECOVERY_SQL], $connection, null, min(30, $this->config->settings['process-timeout']));
            $this->checkResult($result);
            $stdout = $result['stdout'];
            if (str_ends_with($stdout, "\r\n")) {
                $stdout = substr($stdout, 0, -2);
            } elseif (str_ends_with($stdout, "\n") || str_ends_with($stdout, "\r")) {
                $stdout = substr($stdout, 0, -1);
            }
            $parts = explode("\x1f", $stdout);
            if (count($parts) < 4) {
                throw new RuntimeException('Recovery point returned an unexpected shape.');
            }
            $version = $parts[0];
            $uuid = strtolower($parts[1]);
            $logBin = $parts[2];
            $gtid = implode("\x1f", array_slice($parts, 3));
            if ($version === '' || preg_match('/[\r\n]/', $version)) {
                throw new RuntimeException('Cannot read the MySQL server version.');
            }
            if (strlen($version) > 128) {
                $version = substr($version, 0, 128);
                $point['note'] = 'Server version was truncated.';
            }
            $point['version'] = $version;
            if (preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $uuid)) {
                $point['serverUuid'] = $uuid;
            }
            $point['logBin'] = match ($logBin) {
                '1' => true,
                '0' => false,
                default => null,
            };
            $gtid = trim(str_replace(["\r\n", "\n", "\r"], ',', $gtid), ", \t");
            if (strlen($gtid) > 8192) {
                $gtid = substr($gtid, 0, 8192);
                $point['note'] = trim(($point['note'] ?? '') . ' gtid_executed was truncated.');
            }
            $point['gtidExecuted'] = $gtid === '' ? null : $gtid;
            if ($point['logBin'] === false) {
                $point['note'] = trim(($point['note'] ?? '') . ' Binary logging is off.');
            } elseif ($point['logBin'] === true) {
                if ($point['gtidExecuted'] === null) {
                    $point['note'] = trim(($point['note'] ?? '') . ' GTID is off or empty.');
                }
                $status = $this->binlogStatus($connection);
                $point['binlogFile'] = $status['file'];
                $point['binlogPosition'] = $status['position'];
                if ($status['file'] === null && $status['error'] !== null) {
                    $point['note'] = trim(($point['note'] ?? '') . ' ' . $this->redact($status['error']));
                }
            }
        } catch (Throwable $error) {
            $point['error'] = $this->redact($error->getMessage());
            $this->writeLog('error', 'Recovery point unavailable for ' . $name . ': ' . $error->getMessage());
        }
        return $point;
    }

    /** @return array{file: ?string, position: ?int, error: ?string} */
    private function binlogStatus(array $connection): array
    {
        $lastError = 'Binary log status is unavailable.';
        foreach (['SHOW BINARY LOG STATUS', 'SHOW MASTER STATUS'] as $query) {
            $result = $this->runner->run([$this->config->settings['mysql-binary'], '--batch', '--skip-column-names',
                '--execute=' . $query], $connection, null, min(30, $this->config->settings['process-timeout']));
            if ($result['exitCode'] !== 0) {
                $diagnostic = trim($result['stderr']);
                if ($diagnostic !== '') {
                    $lastError = substr($diagnostic, 0, 300);
                }
                continue;
            }
            $lines = preg_split("/\r\n|\n|\r/", trim($result['stdout']));
            $fields = explode("\t", $lines[0] ?? '');
            if (count($fields) >= 2 && preg_match('/^[A-Za-z0-9._-]+$/D', $fields[0]) && preg_match('/^[0-9]+$/D', $fields[1])) {
                return ['file' => $fields[0], 'position' => (int) $fields[1], 'error' => null];
            }
        }
        return ['file' => null, 'position' => null, 'error' => $lastError];
    }

    private function verifyRestoreServers(): void
    {
        $connections = [];
        foreach ($this->config->jobs as $job) {
            $connections[$job['source']] ??= $job['connection'];
        }
        $this->verifyIdentity($connections, null);
    }

    private function verifyIdentity(array $connections, ?array $manifest): void
    {
        $targetId = $this->serverId($this->localConnection());
        foreach ($connections as $source => $connection) {
            try {
                $sourceId = $this->serverId($connection);
            } catch (Throwable $error) {
                if ($manifest === null) {
                    throw $error;
                }
                $recorded = $manifest['sources'][$source]['serverUuid'] ?? null;
                if (!is_string($recorded) || !preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $recorded)) {
                    throw new RuntimeException('Source ' . $source . ' is unreachable and its backup has no server_uuid; restore was refused.');
                }
                $recorded = strtolower($recorded);
                if ($recorded === $targetId) {
                    throw new RuntimeException('Restore target matches the manifest server_uuid for source ' . $source . '.');
                }
                $this->writeLog('info', 'Source ' . $source . ' is unreachable; trusted manifest server_uuid.');
                continue;
            }
            if ($sourceId === $targetId) {
                throw new RuntimeException('Restore target is the same MySQL server as source ' . $source . '.');
            }
        }
    }

    private function serverId(array $connection): string
    {
        $result = $this->runner->run([$this->config->settings['mysql-binary'], '--batch', '--skip-column-names',
            '--execute=SELECT @@server_uuid'], $connection, null, min(30, $this->config->settings['process-timeout']));
        $this->checkResult($result);
        $id = strtolower(trim($result['stdout']));
        if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $id)) {
            throw new RuntimeException('Cannot verify MySQL server identity; restore was refused.');
        }
        return $id;
    }

    private function serverVersion(array $connection): string
    {
        $result = $this->runner->run([$this->config->settings['mysql-binary'], '--batch', '--skip-column-names',
            '--execute=SELECT @@version'], $connection, null, min(30, $this->config->settings['process-timeout']));
        $this->checkResult($result);
        $version = trim($result['stdout']);
        if ($version === '' || preg_match('/[\r\n]/', $version) || strlen($version) > 128) {
            throw new RuntimeException('Cannot read the MySQL server version.');
        }
        return $version;
    }

    private function schemaCount(array $connection, string $database, array $ignoreTables): ?int
    {
        try {
            $sql = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ' . $this->quoteLiteral($database)
                . " AND table_type = 'BASE TABLE'";
            if ($ignoreTables !== []) {
                $quoted = [];
                foreach ($ignoreTables as $table) {
                    $quoted[] = $this->quoteLiteral($table);
                }
                $sql .= ' AND table_name NOT IN (' . implode(',', $quoted) . ')';
            }
            $result = $this->runner->run([$this->config->settings['mysql-binary'], '--batch', '--skip-column-names',
                '--execute=' . $sql], $connection, null, min(30, $this->config->settings['process-timeout']));
            $this->checkResult($result);
            $count = trim($result['stdout']);
            if (!preg_match('/^[0-9]+$/D', $count)) {
                return null;
            }
            return (int) $count;
        } catch (Throwable $error) {
            $this->writeLog('error', 'Table count unavailable for ' . $database . ': ' . $error->getMessage());
            return null;
        }
    }

    private function quoteLiteral(string $value): string
    {
        return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $value) . "'";
    }

    private function localConnection(): array
    {
        $settings = $this->config->settings;
        return ['host' => $settings['localhost-host'], 'port' => $settings['localhost-port'],
            'username' => $settings['localhost-username'], 'password' => $settings['localhost-password']];
    }

    private function encryptionKey(): ?string
    {
        if (!$this->config->settings['encrypt']) {
            return null;
        }
        $key = $this->config->settings['encrypt-key'];
        if (!is_string($key) || strlen($key) !== 32) {
            throw new RuntimeException('Encryption requires a 32-byte key.');
        }
        return $key;
    }

    private function assertAllowlisted(string $database): void
    {
        if (in_array(strtolower($database), ['mysql', 'sys', 'information_schema', 'performance_schema'], true)) {
            throw new RuntimeException('Restoring a MySQL system database is forbidden.');
        }
        if (!in_array($database, $this->config->settings['restore-databases'], true)) {
            throw new RuntimeException('Database ' . $database . ' is not in the restore allowlist.');
        }
    }

    private function newestSuccessfulRunId(): string
    {
        foreach ($this->storage->summaries() as $row) {
            if ($row['status'] === 'success' && is_string($row['completedAt']) && $row['completedAt'] !== '') {
                return $row['runId'];
            }
        }
        throw new RuntimeException('No successful backup is available to drill.');
    }

    private function checkResult(array $result): void
    {
        if ($result['exitCode'] !== 0) {
            $diagnostic = trim($result['stderr'] . "\n" . $result['stdout']);
            if ($diagnostic === '') {
                $diagnostic = 'No diagnostic output was returned.';
            }
            throw new RuntimeException('MySQL command failed (exit ' . $result['exitCode'] . '): ' . $this->redact($diagnostic));
        }
    }

    private function requireChecksum(string $path, string $expected): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            throw new RuntimeException('The archived dump has no SHA-256 checksum; restore was refused.');
        }
        $actual = $this->fingerprint($path);
        if (!hash_equals($expected, $actual)) {
            throw new RuntimeException('Archived dump checksum does not match the manifest; restore was refused.');
        }
    }

    protected function fingerprint(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException('Cannot checksum the archived dump.');
        }
        return $hash;
    }

    private function jobsSucceeded(): bool
    {
        foreach ($this->manifest['jobs'] as $job) {
            if ($job['dump'] !== 'success' || $job['archive'] !== 'success'
                || !in_array($job['restore'], ['success', 'disabled'], true)
                || !in_array($job['drill'] ?? 'disabled', ['success', 'disabled'], true)
                || !in_array($job['anomaly'] ?? 'disabled', ['disabled', 'ok', 'warn', 'skipped'], true)) {
                return false;
            }
        }
        return true;
    }

    private function summary(bool $success, int $elapsed): string
    {
        $jobs = $this->manifest['jobs'];
        $count = static fn(string $phase): int => count(array_filter($jobs, static fn(array $job): bool => ($job[$phase] ?? '') === 'success'));
        $bytes = 0;
        foreach ($jobs as $job) {
            if (is_int($job['bytes'] ?? null) && $job['bytes'] > 0) {
                $bytes += $job['bytes'];
            }
        }
        $message = sprintf('MySQL backup %s [%s]: dump %d/%d, archive %d/%d, restore %s%s, bytes %d, elapsed %ds.',
            $success ? 'succeeded' : 'failed', $this->manifest['runId'], $count('dump'), count($jobs),
            $count('archive'), count($jobs),
            $this->config->settings['restore-enabled'] ? $count('restore') . '/' . count($jobs) : 'disabled',
            $this->config->settings['restore-drill'] ? ', drill ' . $count('drill') . '/' . count($jobs) : '',
            $bytes, $elapsed);
        foreach ($jobs as $job) {
            if (isset($job['error'])) {
                $message .= "\n" . $job['filename'] . ': ' . $job['error'];
            } elseif (($job['anomaly'] ?? '') === 'warn' && is_string($job['anomalyDetail'] ?? null)) {
                $message .= "\n" . $job['filename'] . ': ' . $job['anomalyDetail'];
            }
        }
        if (isset($this->manifest['error'])) {
            $message .= "\n" . $this->manifest['error'];
        }
        return $message;
    }

    private function notify(string $message, bool $logFailure = true): bool
    {
        try {
            if (!(($this->notifier)($this->redact($message)))) {
                throw new RuntimeException('Slack notification returned failure.');
            }
            return true;
        } catch (Throwable $error) {
            $detail = $this->redact($error->getMessage());
            if ($logFailure) {
                $this->writeLog('error', $detail);
            } else {
                fwrite(STDERR, $detail . PHP_EOL);
            }
            return false;
        }
    }

    /** @return resource|null */
    private function acquireLock()
    {
        $lockPath = $this->config->rootPath . '/.mysqldump.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Refusing a linked scheduler lock.');
        }
        $lock = fopen($lockPath, 'c+');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the scheduler lock.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            fwrite(STDERR, "Another scheduler command is already running for this configuration directory.\n");
            return null;
        }
        return $lock;
    }

    private function release(mixed $lock): void
    {
        if (is_resource($this->log)) {
            fclose($this->log);
        }
        $this->log = null;
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function openLog(): void
    {
        $logDirectory = $this->config->rootPath . '/logs';
        BackupStorage::ensureDirectory($logDirectory, $this->config->rootPath);
        $path = $logDirectory . '/scheduler.log';
        if (is_link($path)) {
            throw new RuntimeException('Refusing a linked scheduler log.');
        }
        $this->rotateLog($path);
        $this->log = fopen($path, 'ab');
        if ($this->log === false) {
            throw new RuntimeException('Cannot open the scheduler log.');
        }
    }

    private function rotateLog(string $path): void
    {
        clearstatcache(true, $path);
        if (!is_file($path) || filesize($path) < $this->config->settings['log-max-bytes']) {
            return;
        }
        $keep = $this->config->settings['log-keep'];
        for ($generation = $keep; $generation >= 1; $generation--) {
            $from = $generation === 1 ? $path : $path . '.' . ($generation - 1);
            $to = $path . '.' . $generation;
            if (is_link($from) || is_link($to)) {
                throw new RuntimeException('Refusing a linked scheduler log.');
            }
            if ($generation === $keep && file_exists($to) && !unlink($to)) {
                throw new RuntimeException('Cannot rotate the scheduler log.');
            }
            if (file_exists($from) && !rename($from, $to)) {
                throw new RuntimeException('Cannot rotate the scheduler log.');
            }
        }
    }

    private function ensureFreeSpace(): void
    {
        $minimum = $this->config->settings['min-free-megabytes'] * 1048576;
        if ($minimum < 1) {
            return;
        }
        $free = disk_free_space($this->config->rootPath);
        if ($free === false || $free < $minimum) {
            $available = $free === false ? 'unknown' : (string) (int) $free;
            throw new RuntimeException('Not enough free space for a backup. Available bytes: ' . $available . ', required bytes: ' . $minimum . '.');
        }
    }

    private function writeLog(string $level, string $message): void
    {
        $line = json_encode(['time' => date(DATE_ATOM), 'level' => $level, 'message' => $this->redact($message)],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
        if (!is_resource($this->log) || fwrite($this->log, $line) !== strlen($line) || !fflush($this->log)) {
            throw new RuntimeException('Cannot write the scheduler log.');
        }
        echo $line;
    }

    private function redact(string $message): string
    {
        $secrets = [$this->config->settings['localhost-password'], $this->config->settings['slack-url']];
        $key = $this->config->settings['encrypt-key'] ?? '';
        if (is_string($key) && $key !== '') {
            $secrets[] = $key;
            $secrets[] = bin2hex($key);
        }
        foreach ($this->config->jobs as $job) {
            $secrets[] = $job['connection']['password'];
        }
        $secrets = array_values(array_unique(array_filter($secrets, static fn(string $secret): bool => $secret !== '')));
        usort($secrets, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));
        return str_replace($secrets, '[REDACTED]', $message);
    }
}
