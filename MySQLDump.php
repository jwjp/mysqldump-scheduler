<?php

declare(strict_types=1);

require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/ProcessRunner.php';
require_once __DIR__ . '/src/BackupStorage.php';
require_once __DIR__ . '/src/SlackNotifier.php';
require_once __DIR__ . '/src/Scheduler.php';

// Including this file for tests or another CLI does not start a backup.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

date_default_timezone_set('Asia/Seoul');
$rootPath = __DIR__;
$mode = 'run';
$only = null;
$restoreRun = null;
$exclusive = "Use only one of --check, --list, --verify, --probe, --health, --drill, --restore-run, --prune-mirror, or --prune-failed.\n";
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help' || $argument === '-h') {
        echo "Usage: php MySQLDump.php [--config-dir=PATH] [--check|--list|--verify|--probe|--health|--drill|--restore-run=RUNID|--prune-mirror|--prune-failed] [--only=SOURCE[/DATABASE]]\n";
        echo "--check         Validate configuration without connecting or writing backups.\n";
        echo "--list          Show recorded backup runs. Read-only, and does not take the lock.\n";
        echo "--verify        Recompute SHA-256 checksums. Decrypts when encryption is configured.\n";
        echo "--probe         Connect to each selected server without dumping data.\n";
        echo "--health        Fail when the newest backup failed, or the newest success is missing or too old.\n";
        echo "--drill         Restore the newest successful backup into a scratch database, then drop it.\n";
        echo "--restore-run   Restore one successful archived run onto the loopback allowlist.\n";
        echo "--prune-mirror  Delete expired successful copies in the configured mirror directory.\n";
        echo "--prune-failed  Delete expired failed backups and partial files. Successes are kept.\n";
        echo "--only          Limit a backup, --check, --probe, --drill, or --restore-run to one source or source/database.\n";
        exit(0);
    }
    if (in_array($argument, ['--check', '--list', '--verify', '--probe', '--health', '--drill', '--prune-mirror', '--prune-failed'], true)) {
        if ($mode !== 'run') {
            fwrite(STDERR, $exclusive);
            exit(2);
        }
        $mode = substr($argument, 2);
        continue;
    }
    if (str_starts_with($argument, '--restore-run=') && strlen($argument) > 14) {
        if ($mode !== 'run' || $restoreRun !== null) {
            fwrite(STDERR, $exclusive);
            exit(2);
        }
        $restoreRun = substr($argument, 14);
        $mode = 'restore-run';
        continue;
    }
    if (str_starts_with($argument, '--only=') && strlen($argument) > 7) {
        if ($only !== null) {
            fwrite(STDERR, "Unknown or invalid argument. Use --help.\n");
            exit(2);
        }
        $only = substr($argument, 7);
        continue;
    }
    if (str_starts_with($argument, '--config-dir=') && strlen($argument) > 13) {
        $rootPath = substr($argument, 13);
        continue;
    }
    fwrite(STDERR, "Unknown or invalid argument. Use --help.\n");
    exit(2);
}

if ($only !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}(?:\/[A-Za-z0-9_][A-Za-z0-9_$-]{0,63})?$/D', $only)) {
    fwrite(STDERR, "The --only selector must be SOURCE or SOURCE/DATABASE.\n");
    exit(2);
}
if ($mode === 'restore-run' && !preg_match('/^[0-9]{6}-[a-f0-9]{16}$/D', (string) $restoreRun)) {
    fwrite(STDERR, "The --restore-run value must be a run id (HHMMSS- plus 16 hex characters).\n");
    exit(2);
}
if ($only !== null && in_array($mode, ['list', 'verify', 'health', 'prune-mirror', 'prune-failed'], true)) {
    fwrite(STDERR, "--only cannot be combined with --list, --verify, --health, --prune-mirror, or --prune-failed.\n");
    exit(2);
}

try {
    if ($mode === 'list' || $mode === 'verify') {
        $root = realpath($rootPath);
        if ($root === false || !is_dir($root)) {
            throw new InvalidArgumentException('The configuration root must be an existing directory.');
        }
        $storage = new MySQLDumpScheduler\BackupStorage($root);
        if ($mode === 'list') {
            exit(renderList($storage->summaries()));
        }
        $key = null;
        $note = null;
        try {
            $loaded = MySQLDumpScheduler\Config::load($root);
            if ($loaded->settings['encrypt']) {
                $key = $loaded->settings['encrypt-key'];
            }
        } catch (Throwable) {
            $note = 'Encryption was not checked because configuration could not be loaded.';
        }
        $code = renderVerify($storage->verify(is_string($key) && $key !== '' ? $key : null));
        if ($note !== null) {
            echo $note . PHP_EOL;
            fwrite(STDERR, $note . PHP_EOL);
        }
        exit($code);
    }

    $config = MySQLDumpScheduler\Config::load($rootPath);
    if ($only !== null) {
        $config = $config->only($only);
    }
    if ($mode === 'check') {
        echo sprintf("Configuration OK: %d database(s), restore %s, compression %s, mirror %s, encryption %s, preflight %s, anomaly %s, tls %s.\n", count($config->jobs),
            $config->settings['restore-enabled'] ? 'enabled' : 'disabled',
            $config->settings['compress'] ? 'enabled' : 'disabled',
            $config->settings['mirror-directory'] !== '' ? 'enabled' : 'disabled',
            $config->settings['encrypt'] ? 'enabled' : 'disabled',
            $config->settings['preflight'] ? 'enabled' : 'disabled',
            $config->settings['anomaly-check'],
            $config->settings['ssl-mode']);
        exit(0);
    }
    $scheduler = new MySQLDumpScheduler\Scheduler($config);
    if ($mode === 'health') {
        exit($scheduler->health());
    }
    exit(match ($mode) {
        'probe' => $scheduler->probe(),
        'drill' => $scheduler->drill(),
        'restore-run' => $scheduler->restoreRun((string) $restoreRun),
        'prune-mirror' => $scheduler->pruneMirror(),
        'prune-failed' => $scheduler->pruneFailed(),
        default => $scheduler->run(),
    });
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(str_starts_with($error->getMessage(), 'The --only') ? 2 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

function renderList(array $rows): int
{
    if ($rows === []) {
        echo "No backup runs found.\n";
        return 0;
    }
    echo sprintf("%-8s  %-23s  %-10s  %-7s  %12s  %8s  %s\n", 'DATE', 'RUN ID', 'STATUS', 'JOBS', 'BYTES', 'ELAPSED', 'COMPLETED');
    $bytes = 0;
    $failed = 0;
    foreach ($rows as $row) {
        $bytes += $row['bytes'];
        if ($row['status'] !== 'success') {
            $failed++;
        }
        echo sprintf("%-8s  %-23s  %-10s  %3d/%-3d  %12d  %8s  %s\n",
            $row['date'], $row['runId'], $row['status'], $row['succeeded'], $row['jobs'], $row['bytes'],
            $row['elapsedSeconds'] === null ? '-' : $row['elapsedSeconds'] . 's', $row['completedAt'] ?? '-');
    }
    echo sprintf("%d run(s), %d not successful. Recorded archive bytes: %d. Failed runs stay until --prune-failed removes those past retention.\n",
        count($rows), $failed, $bytes);
    return 0;
}

function renderVerify(array $results): int
{
    if ($results === []) {
        echo "No archived dumps to verify.\n";
        return 0;
    }
    $problems = 0;
    $checked = 0;
    $legacy = 0;
    foreach ($results as $result) {
        if ($result['result'] === 'legacy') {
            $legacy++;
        } elseif ($result['result'] === 'ok') {
            $checked++;
        } else {
            $problems++;
        }
        echo sprintf("%-10s  %s  %s\n", $result['result'], $result['runId'], $result['filename']);
    }
    echo sprintf("Verified %d file(s), %d problem(s), %d legacy file(s) without a checksum.\n", $checked, $problems, $legacy);
    return $problems === 0 ? 0 : 1;
}
