<?php

declare(strict_types=1);

use MySQLDumpScheduler\BackupStorage;
use MySQLDumpScheduler\Config;
use MySQLDumpScheduler\ProcessRunner;
use MySQLDumpScheduler\Scheduler;

class BackupFixtureRunner extends ProcessRunner
{
    public int $dumpExit = 0;
    public int $restoreExit = 0;
    public int $preflightExit = 0;
    public int $sourceCount = 2;
    public int $payloadBytes = 0;
    public ?int $drillCount = null;
    public bool $sameServer = false;
    public bool $emptyDump = false;
    public bool $failVersion = false;
    public bool $failSource = false;
    public bool $failSourceCount = false;
    public string $diagnostic = '';
    public string $restoredSql = '';
    public array $restored = [];
    public array $calls = [];

    public function run(array $arguments, array $connection, ?string $inputFile = null, int $timeoutSeconds = 3600, ?string $stdoutFile = null): array
    {
        $this->calls[] = ['arguments' => $arguments, 'inputFile' => $inputFile, 'stdoutFile' => $stdoutFile];
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--execute=')) {
                return $this->executeQuery(substr($argument, 10), $connection);
            }
        }
        if ($stdoutFile !== null) {
            $sql = $this->emptyDump ? '' : $this->fixtureSql();
            file_put_contents($stdoutFile, $sql === '' ? '' : gzencode($sql, 6));
            return ['exitCode' => $this->dumpExit, 'stdout' => '', 'stderr' => $this->diagnostic];
        }
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--result-file=')) {
                $preflight = in_array('--no-data', $arguments, true);
                $payload = $preflight
                    ? ($this->preflightExit === 0 ? "-- preflight\n" : '')
                    : ($this->emptyDump ? '' : $this->fixtureSql());
                file_put_contents(substr($argument, strlen('--result-file=')), $payload);
                return ['exitCode' => $preflight ? $this->preflightExit : $this->dumpExit, 'stdout' => '', 'stderr' => $this->diagnostic];
            }
        }
        assertTrue($inputFile !== null && str_ends_with($inputFile, '.sql'), 'Only published SQL may be restored.');
        assertTrue(is_file($inputFile) && filesize($inputFile) > 0, 'Restore must read the archived file.');
        $this->restoredSql = (string) file_get_contents($inputFile);
        $this->restored[] = $this->restoredSql;
        return ['exitCode' => $this->restoreExit, 'stdout' => '', 'stderr' => $this->diagnostic];
    }

    private function executeQuery(string $sql, array $connection): array
    {
        if ($sql === 'SELECT @@server_uuid') {
            if ($this->failSource && ($connection['host'] ?? '') !== '127.0.0.1') {
                return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'source down'];
            }
            $uuid = ($this->sameServer || $connection['host'] === '127.0.0.1')
                ? '11111111-1111-1111-1111-111111111111' : '22222222-2222-2222-2222-222222222222';
            return ['exitCode' => 0, 'stdout' => $uuid . "\n", 'stderr' => ''];
        }
        if ($sql === 'SELECT @@version') {
            if ($this->failVersion) {
                return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'cannot connect with backup-secret'];
            }
            return ['exitCode' => 0, 'stdout' => "8.0.36-fixture\n", 'stderr' => ''];
        }
        if (str_starts_with($sql, 'SELECT CONCAT_WS(CHAR(31)')) {
            $uuid = ($this->sameServer || $connection['host'] === '127.0.0.1')
                ? '11111111-1111-1111-1111-111111111111' : '22222222-2222-2222-2222-222222222222';
            return ['exitCode' => 0, 'stdout' => "8.0.36-fixture\x1f{$uuid}\x1f1\x1f\n", 'stderr' => ''];
        }
        if ($sql === 'SHOW BINARY LOG STATUS' || $sql === 'SHOW MASTER STATUS') {
            return ['exitCode' => 0, 'stdout' => "binlog.000001\t154\n", 'stderr' => ''];
        }
        if (str_contains($sql, 'information_schema.tables')) {
            if ($this->failSourceCount && !str_contains($sql, '__drill')) {
                return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'count denied'];
            }
            $count = str_contains($sql, '__drill') ? ($this->drillCount ?? $this->sourceCount) : $this->sourceCount;
            return ['exitCode' => 0, 'stdout' => $count . "\n", 'stderr' => ''];
        }
        if (str_starts_with($sql, 'DROP DATABASE IF EXISTS ')) {
            return ['exitCode' => 0, 'stdout' => '', 'stderr' => ''];
        }
        return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'unexpected sql'];
    }

    private function fixtureSql(): string
    {
        $sql = "-- fixture SQL; no real database is contacted\n"
            . "-- Current Database: `app`\n"
            . "/*!40000 DROP DATABASE IF EXISTS `app`*/;\n"
            . "CREATE DATABASE /*!32312 IF NOT EXISTS*/ `app`;\n"
            . "USE `app`;\n"
            . "INSERT INTO t VALUES ('app');\n"
            . "SELECT 1;\n";
        if ($this->payloadBytes > 0) {
            $sql .= '-- pad ' . str_repeat('x', $this->payloadBytes) . "\n";
        }
        return $sql;
    }
}

function schedulerConfig(string $root, bool $restore = false, string $extra = ''): Config
{
    $settings = "slack-url = \"\"\nrestore-enabled = " . ($restore ? 'true' : 'false') . "\n" . $extra;
    if ($restore) {
        $settings .= "localhost-host = 127.0.0.1\nlocalhost-username = restore_user\nlocalhost-password = restore-secret\nrestore-databases[] = app\n";
    }
    file_put_contents($root . '/settings.ini', $settings);
    file_put_contents($root . '/database.ini', "[primary]\nhost = source.example.test\nusername = backup_user\npassword = backup-secret\ndatabase[] = app\nignore-table[0] = cache,queue\n");
    return Config::load($root);
}

function onlyManifest(string $root): array
{
    $files = glob($root . '/sql_storage/*/*/manifest.json');
    assertSameValue(1, count($files));
    return json_decode(file_get_contents($files[0]), true, 512, JSON_THROW_ON_ERROR);
}

function newestManifest(string $root): array
{
    $files = glob($root . '/sql_storage/*/*/manifest.json');
    assertTrue(is_array($files) && $files !== []);
    usort($files, static fn(string $left, string $right): int => $right <=> $left);
    return json_decode((string) file_get_contents($files[0]), true, 512, JSON_THROW_ON_ERROR);
}

function backupCalls(BackupFixtureRunner $runner): array
{
    return array_values(array_filter($runner->calls, static function (array $call): bool {
        foreach ($call['arguments'] as $argument) {
            if (str_starts_with($argument, '--execute=') || $argument === '--no-data') {
                return false;
            }
        }
        return true;
    }));
}

return [
    'scheduler archives unique complete backups on same-day reruns' => function (): void {
        $root = tempDir();
        try {
            $config = schedulerConfig($root);
            $runner = new BackupFixtureRunner();
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            $files = glob($root . '/sql_storage/*/*/*.sql');
            assertSameValue(2, count($files));
            assertTrue(dirname($files[0]) !== dirname($files[1]));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.partial'));
            foreach (glob($root . '/sql_storage/*/*/manifest.json') as $path) {
                $manifest = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                assertSameValue('success', $manifest['status']);
                assertSameValue('disabled', $manifest['jobs'][0]['restore']);
                assertSameValue('disabled', $manifest['jobs'][0]['anomaly']);
            }
            $argv = backupCalls($runner)[0]['arguments'];
            foreach (['--routines', '--events', '--triggers', '--single-transaction', '--ignore-table=app.cache', '--ignore-table=app.queue'] as $flag) {
                assertTrue(in_array($flag, $argv, true), 'Missing backup scope: ' . $flag);
            }
        } finally {
            removeTree($root);
        }
    },
    'scheduler preserves earlier backups and never restores a failed partial dump' => function (): void {
        $root = tempDir();
        try {
            $config = schedulerConfig($root, true);
            $runner = new BackupFixtureRunner();
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            $archive = glob($root . '/sql_storage/*/*/*.sql')[0];
            $before = hash_file('sha256', $archive);
            $runner->calls = [];
            $runner->dumpExit = 2;
            $runner->diagnostic = 'dump failed with backup-secret';
            assertSameValue(1, (new Scheduler($config, $runner))->run());
            assertSameValue($before, hash_file('sha256', $archive));
            assertSameValue(1, count(glob($root . '/sql_storage/*/*/*.sql')));
            assertSameValue(1, count(glob($root . '/sql_storage/*/*/*.partial')));
            assertSameValue(1, count(backupCalls($runner)));
            foreach (glob($root . '/sql_storage/*/*/manifest.json') as $manifest) {
                assertTrue(!str_contains(file_get_contents($manifest), 'backup-secret'));
            }
            assertTrue(!str_contains(file_get_contents($root . '/logs/scheduler.log'), 'backup-secret'));
        } finally {
            removeTree($root);
        }
    },
    'scheduler refuses an empty successful dump and skips restore' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $runner->emptyDump = true;
            assertSameValue(1, (new Scheduler(schedulerConfig($root, true), $runner))->run());
            $job = onlyManifest($root)['jobs'][0];
            assertSameValue('success', $job['dump']);
            assertSameValue('failed', $job['archive']);
            assertSameValue('skipped', $job['restore']);
            assertSameValue([], glob($root . '/sql_storage/*/*/*.sql'));
            assertSameValue(1, count(backupCalls($runner)));
        } finally {
            removeTree($root);
        }
    },
    'scheduler treats archive errors as failure and preserves the partial' => function (): void {
        $root = tempDir();
        try {
            $storage = new class($root) extends BackupStorage {
                public function publish(string $filename, ?string $key = null): string { throw new RuntimeException('simulated archive failure'); }
            };
            $runner = new BackupFixtureRunner();
            assertSameValue(1, (new Scheduler(schedulerConfig($root, true), $runner, $storage))->run());
            assertSameValue('failed', onlyManifest($root)['jobs'][0]['archive']);
            assertSameValue(1, count(glob($root . '/sql_storage/*/*/*.partial')));
            assertSameValue(1, count(backupCalls($runner)));
        } finally {
            removeTree($root);
        }
    },
    'scheduler rejects equal server UUIDs before dumping or restoring' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $runner->sameServer = true;
            assertSameValue(1, (new Scheduler(schedulerConfig($root, true), $runner))->run());
            assertSameValue([], backupCalls($runner));
            assertSameValue('failed', onlyManifest($root)['status']);
            assertTrue(str_contains(onlyManifest($root)['error'], 'same MySQL server'));
        } finally {
            removeTree($root);
        }
    },
    'scheduler keeps the archived dump when restoration fails without diagnostics' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $runner->restoreExit = 17;
            assertSameValue(1, (new Scheduler(schedulerConfig($root, true), $runner))->run());
            $manifest = onlyManifest($root);
            assertSameValue('failed', $manifest['status']);
            assertSameValue('success', $manifest['jobs'][0]['archive']);
            assertSameValue('failed', $manifest['jobs'][0]['restore']);
            assertTrue(str_contains($manifest['jobs'][0]['error'], 'exit 17'));
            assertTrue(str_contains($manifest['jobs'][0]['error'], 'No diagnostic output'));
            assertSameValue(1, count(glob($root . '/sql_storage/*/*/*.sql')));
        } finally {
            removeTree($root);
        }
    },
    'scheduler continues backup after notification failure but returns failure' => function (): void {
        $root = tempDir();
        try {
            $notifications = 0;
            $notifier = static function () use (&$notifications): bool { $notifications++; return false; };
            assertSameValue(4, (new Scheduler(schedulerConfig($root), new BackupFixtureRunner(), null, $notifier))->run());
            assertSameValue(2, $notifications);
            $manifest = onlyManifest($root);
            assertSameValue('failed', $manifest['notifications']);
            assertSameValue('success', $manifest['status']);
            assertSameValue('success', $manifest['jobs'][0]['archive']);
        } finally {
            removeTree($root);
        }
    },
    'scheduler reports retention failure in manifest and exit status' => function (): void {
        $root = tempDir();
        try {
            $storage = new class($root) extends BackupStorage {
                public function prune(int $retentionDays): void { throw new RuntimeException('simulated retention failure'); }
            };
            assertSameValue(1, (new Scheduler(schedulerConfig($root), new BackupFixtureRunner(), $storage))->run());
            assertSameValue('failed', onlyManifest($root)['retention']);
            assertSameValue('failed', onlyManifest($root)['status']);
        } finally {
            removeTree($root);
        }
    },
    'scheduler prevents concurrent runs with a persistent lock file' => function (): void {
        $root = tempDir();
        $lock = null;
        try {
            $config = schedulerConfig($root);
            $lock = fopen($root . '/.mysqldump.lock', 'c+');
            assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $runner = new BackupFixtureRunner();
            assertSameValue(3, (new Scheduler($config, $runner))->run());
            assertSameValue([], $runner->calls);
            assertTrue(!is_dir($root . '/sql_storage'));
            flock($lock, LOCK_UN);
            fclose($lock);
            $lock = null;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
        } finally {
            if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
            removeTree($root);
        }
    },
    'scheduler records checksums and can back up a single selected database' => function (): void {
        $root = tempDir();
        try {
            file_put_contents($root . '/settings.ini', "slack-url = \"\"\nrestore-enabled = false\n");
            file_put_contents($root . '/database.ini', "[primary]\nhost = source.example.test\nusername = backup_user\npassword = backup-secret\ndatabase[] = app\ndatabase[] = orders\n");
            $runner = new BackupFixtureRunner();
            assertSameValue(0, (new Scheduler(Config::load($root)->only('primary/orders'), $runner))->run());
            $manifest = onlyManifest($root);
            assertSameValue(1, count($manifest['jobs']));
            assertSameValue('orders', $manifest['jobs'][0]['database']);
            assertSameValue('dump-001-primary-orders.sql', $manifest['jobs'][0]['filename']);
            $archive = glob($root . '/sql_storage/*/*/*.sql')[0];
            assertSameValue(hash_file('sha256', $archive), $manifest['jobs'][0]['sha256']);
            assertSameValue(1, count(backupCalls($runner)));
        } finally {
            removeTree($root);
        }
    },
    'scheduler compresses dumps and restores the inflated SQL' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            assertSameValue(0, (new Scheduler(schedulerConfig($root, true, "compress = true\n"), $runner))->run());
            $archives = glob($root . '/sql_storage/*/*/*.sql.gz');
            assertSameValue(1, count($archives));
            assertSameValue("\x1f\x8b", substr((string) file_get_contents($archives[0]), 0, 2));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.sql'));
            $dump = backupCalls($runner)[0];
            assertTrue(is_string($dump['stdoutFile']) && str_ends_with($dump['stdoutFile'], '.sql.gz.partial'));
            foreach ($dump['arguments'] as $argument) {
                assertTrue(!str_starts_with($argument, '--result-file='), 'Compressed dumps stream instead of using a plain result file.');
            }
            assertTrue(str_contains($runner->restoredSql, 'SELECT 1'));
            $manifest = onlyManifest($root);
            assertSameValue(hash_file('sha256', $archives[0]), $manifest['jobs'][0]['sha256']);
            assertSameValue('success', $manifest['jobs'][0]['restore']);
            foreach (scandir(dirname($archives[0])) as $entry) {
                assertTrue(!str_starts_with($entry, '.restore-'), 'Decompressed SQL must not remain in the run directory.');
            }
        } finally {
            removeTree($root);
        }
    },
    'scheduler refuses to restore a dump whose checksum changed' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $scheduler = new class(schedulerConfig($root, true), $runner) extends Scheduler {
                private int $fingerprints = 0;

                protected function fingerprint(string $path): string
                {
                    $hash = parent::fingerprint($path);
                    if (++$this->fingerprints === 1) {
                        $handle = fopen($path, 'c+b');
                        assertTrue(is_resource($handle));
                        fwrite($handle, 'X');
                        fclose($handle);
                    }
                    return $hash;
                }
            };
            assertSameValue(1, $scheduler->run());
            $job = onlyManifest($root)['jobs'][0];
            assertSameValue('success', $job['archive']);
            assertSameValue('failed', $job['restore']);
            assertTrue(str_contains($job['error'], 'checksum'));
            assertSameValue(1, count(glob($root . '/sql_storage/*/*/*.sql')));
            assertSameValue('', $runner->restoredSql);
        } finally {
            removeTree($root);
        }
    },
    'scheduler mirrors a successful run and keeps the copy when checksums match' => function (): void {
        $root = tempDir();
        $mirror = tempDir();
        try {
            $extra = 'mirror-directory = "' . str_replace('\\', '/', $mirror) . "\"\n";
            assertSameValue(0, (new Scheduler(schedulerConfig($root, false, $extra), new BackupFixtureRunner()))->run());
            $primary = glob($root . '/sql_storage/*/*/*.sql')[0];
            $copied = glob($mirror . '/*/*/*.sql')[0];
            assertSameValue(hash_file('sha256', $primary), hash_file('sha256', $copied));
            $manifest = onlyManifest($root);
            $mirrored = json_decode((string) file_get_contents(dirname($copied) . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            assertSameValue('success', $manifest['mirror']);
            assertSameValue($manifest['status'], $mirrored['status']);
            assertSameValue($manifest['jobs'][0]['sha256'], $mirrored['jobs'][0]['sha256']);
        } finally {
            removeTree($root);
            removeTree($mirror);
        }
    },
    'scheduler stops before dumping when free space is below the configured floor' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            assertSameValue(1, (new Scheduler(schedulerConfig($root, false, "min-free-megabytes = 100000000\n"), $runner))->run());
            assertSameValue([], $runner->calls);
            assertTrue(!is_dir($root . '/sql_storage'));
            assertTrue(str_contains((string) file_get_contents($root . '/logs/scheduler.log'), 'Not enough free space'));
        } finally {
            removeTree($root);
        }
    },
    'scheduler rotates the log once it crosses the size limit' => function (): void {
        $root = tempDir();
        try {
            $config = schedulerConfig($root, false, "log-max-bytes = 256\nlog-keep = 2\n");
            $runner = new BackupFixtureRunner();
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            file_put_contents($root . '/logs/scheduler.log', str_repeat('x', 400) . "\n", FILE_APPEND);
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            assertTrue(is_file($root . '/logs/scheduler.log.1'));
            assertTrue(str_contains((string) file_get_contents($root . '/logs/scheduler.log.1'), 'xxxx'));
            assertTrue(!is_file($root . '/logs/scheduler.log.3'));
        } finally {
            removeTree($root);
        }
    },
    'probe checks connectivity without creating a backup' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            assertSameValue(0, (new Scheduler(schedulerConfig($root, true), $runner))->probe());
            assertTrue(!is_dir($root . '/sql_storage'));
            $log = (string) file_get_contents($root . '/logs/scheduler.log');
            assertTrue(str_contains($log, '8.0.36-fixture'));
            assertTrue(str_contains($log, 'different MySQL server'));
            $runner->failVersion = true;
            $runner->calls = [];
            assertSameValue(1, (new Scheduler(schedulerConfig($root), $runner))->probe());
            assertTrue(!str_contains((string) file_get_contents($root . '/logs/scheduler.log'), 'backup-secret'));
            assertSameValue([], array_filter($runner->calls, static fn(array $call): bool => in_array('--execute=SELECT @@server_uuid', $call['arguments'], true)));
            $runner->failVersion = false;
            $runner->sameServer = true;
            assertSameValue(1, (new Scheduler(schedulerConfig($root, true), $runner))->probe());
            assertTrue(str_contains((string) file_get_contents($root . '/logs/scheduler.log'), 'same MySQL server'));
        } finally {
            removeTree($root);
        }
    },
    'scheduler records a recovery point without failing when binlog details exist' => function (): void {
        $root = tempDir();
        try {
            assertSameValue(0, (new Scheduler(schedulerConfig($root), new BackupFixtureRunner()))->run());
            $source = onlyManifest($root)['sources']['primary'];
            assertSameValue('8.0.36-fixture', $source['version']);
            assertSameValue('22222222-2222-2222-2222-222222222222', $source['serverUuid']);
            assertSameValue(true, $source['logBin']);
            assertSameValue(null, $source['gtidExecuted']);
            assertSameValue('binlog.000001', $source['binlogFile']);
            assertSameValue(154, $source['binlogPosition']);
            assertSameValue(2, onlyManifest($root)['jobs'][0]['tableCount']);
        } finally {
            removeTree($root);
        }
    },
    'scheduler skips the full dump when privilege preflight fails' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $runner->preflightExit = 9;
            assertSameValue(1, (new Scheduler(schedulerConfig($root), $runner))->run());
            $job = onlyManifest($root)['jobs'][0];
            assertSameValue('failed', $job['dump']);
            assertSameValue('skipped', $job['archive']);
            assertSameValue([], backupCalls($runner));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.sql*'));
            assertSameValue([], glob($root . '/sql_storage/*/*/.preflight-*'));
        } finally {
            removeTree($root);
        }
    },
    'scheduler streams gzip and encrypts the compressed bytes' => function (): void {
        $root = tempDir();
        try {
            file_put_contents($root . '/backup.key', random_bytes(32));
            $runner = new BackupFixtureRunner();
            $extra = "compress = true\nencrypt = true\nencrypt-key-file = backup.key\n";
            assertSameValue(0, (new Scheduler(schedulerConfig($root, true, $extra), $runner))->run());
            assertSameValue(1, count(glob($root . '/sql_storage/*/*/*.sql.gz.enc')));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.sql'));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.gz'));
            assertTrue(str_contains($runner->restoredSql, 'SELECT 1'));
            assertTrue(str_contains($runner->restoredSql, 'USE `app`'));
            $dump = backupCalls($runner)[0];
            assertTrue(is_string($dump['stdoutFile']) && str_ends_with($dump['stdoutFile'], '.sql.gz.partial'));
        } finally {
            removeTree($root);
        }
    },
    'scheduler encrypts the archived bytes and restores plaintext' => function (): void {
        $root = tempDir();
        try {
            $key = random_bytes(32);
            file_put_contents($root . '/backup.key', bin2hex($key));
            $runner = new BackupFixtureRunner();
            $extra = "encrypt = true\nencrypt-key-file = backup.key\n";
            assertSameValue(0, (new Scheduler(schedulerConfig($root, true, $extra), $runner))->run());
            $archives = glob($root . '/sql_storage/*/*/*.sql.enc');
            assertSameValue(1, count($archives));
            assertSameValue('MDS1', substr((string) file_get_contents($archives[0]), 0, 4));
            assertTrue(str_contains($runner->restoredSql, 'SELECT 1'));
            assertTrue(str_contains($runner->restoredSql, 'USE `app`'));
            $manifest = onlyManifest($root);
            assertSameValue(hash_file('sha256', $archives[0]), $manifest['jobs'][0]['sha256']);
            $stored = (string) file_get_contents($archives[0]);
            $manifestText = (string) file_get_contents(dirname($archives[0]) . '/manifest.json');
            assertTrue(!str_contains($manifestText, bin2hex($key)));
            assertTrue(!str_contains($manifestText, $key));
            assertTrue(!str_contains((string) file_get_contents($root . '/logs/scheduler.log'), bin2hex($key)));
            $stored[strlen($stored) - 1] = $stored[strlen($stored) - 1] === 'A' ? 'B' : 'A';
            file_put_contents($archives[0], $stored);
            $runner->failSource = false;
            assertSameValue(1, (new Scheduler(schedulerConfig($root, true, $extra), $runner))->restoreRun($manifest['runId']));
        } finally {
            removeTree($root);
        }
    },
    'scheduler drills a scratch database and drops only that name' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $extra = "restore-drill = true\nlocalhost-host = 127.0.0.1\nlocalhost-username = restore_user\nlocalhost-password = restore-secret\nrestore-databases[] = app\n";
            assertSameValue(0, (new Scheduler(schedulerConfig($root, false, $extra), $runner))->run());
            $job = onlyManifest($root)['jobs'][0];
            assertSameValue('disabled', $job['restore']);
            assertSameValue('success', $job['drill']);
            assertTrue(str_contains($runner->restoredSql, 'USE `app__drill`'));
            assertTrue(str_contains($runner->restoredSql, "VALUES ('app')"));
            assertTrue(!str_contains($runner->restoredSql, 'USE `app`'));
            $archive = (string) file_get_contents(glob($root . '/sql_storage/*/*/*.sql')[0]);
            assertTrue(str_contains($archive, 'USE `app`'));
            $drops = [];
            foreach ($runner->calls as $call) {
                foreach ($call['arguments'] as $argument) {
                    if (str_starts_with($argument, '--execute=DROP DATABASE')) {
                        $drops[] = $argument;
                    }
                }
            }
            assertSameValue(['--execute=DROP DATABASE IF EXISTS `app__drill`'], $drops);
        } finally {
            removeTree($root);
        }
    },
    'scheduler fails a drill whose scratch table count does not match' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $runner->drillCount = 9;
            $extra = "restore-drill = true\nlocalhost-host = 127.0.0.1\nlocalhost-username = restore_user\nlocalhost-password = restore-secret\nrestore-databases[] = app\n";
            assertSameValue(1, (new Scheduler(schedulerConfig($root, false, $extra), $runner))->run());
            $job = onlyManifest($root)['jobs'][0];
            assertSameValue('failed', $job['drill']);
            assertTrue(str_contains($job['error'], 'base tables'));
            $drops = 0;
            foreach ($runner->calls as $call) {
                foreach ($call['arguments'] as $argument) {
                    if ($argument === '--execute=DROP DATABASE IF EXISTS `app__drill`') {
                        $drops++;
                    }
                }
            }
            assertSameValue(1, $drops);
        } finally {
            removeTree($root);
        }
    },
    'scheduler restores an archived run from the manifest uuid when the source is down' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $config = schedulerConfig($root, true);
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            $manifest = onlyManifest($root);
            $runner->failSource = true;
            $runner->restoredSql = '';
            assertSameValue(0, (new Scheduler($config, $runner))->restoreRun($manifest['runId']));
            assertTrue(str_contains($runner->restoredSql, 'SELECT 1'));
            assertTrue(str_contains((string) file_get_contents($root . '/logs/scheduler.log'), 'trusted manifest server_uuid'));
            $path = glob($root . '/sql_storage/*/*/manifest.json')[0];
            $manifest['sources']['primary']['serverUuid'] = '11111111-1111-1111-1111-111111111111';
            file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
            $runner->restored = [];
            assertSameValue(1, (new Scheduler($config, $runner))->restoreRun($manifest['runId']));
            assertSameValue([], $runner->restored);
        } finally {
            removeTree($root);
        }
    },
    'scheduler health reports a fresh backup and a stale one' => function (): void {
        $root = tempDir();
        try {
            $config = schedulerConfig($root);
            assertSameValue(5, (new Scheduler($config))->health());
            assertTrue(!is_dir($root . '/logs'));
            $stale = $root . '/sql_storage/20000101/010101-0000000000000001';
            mkdir($stale, 0700, true);
            file_put_contents($stale . '/manifest.json', json_encode([
                'schema' => 1, 'status' => 'success', 'runId' => '010101-0000000000000001',
                'completedAt' => '2000-01-01T00:00:00+09:00', 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            assertSameValue(5, (new Scheduler($config))->health());
            $fresh = $root . '/sql_storage/' . date('Ymd') . '/120000-0000000000000002';
            mkdir($fresh, 0700, true);
            file_put_contents($fresh . '/manifest.json', json_encode([
                'schema' => 1, 'status' => 'success', 'runId' => '120000-0000000000000002',
                'completedAt' => date(DATE_ATOM), 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            assertSameValue(0, (new Scheduler($config))->health());
            assertTrue(!is_file($root . '/logs/scheduler.log'));
        } finally {
            removeTree($root);
        }
    },
    'health fails when the newest backup failed even if a recent success exists' => function (): void {
        $root = tempDir();
        try {
            $config = schedulerConfig($root);
            $date = $root . '/sql_storage/' . date('Ymd');
            $success = $date . '/120000-0000000000000001';
            $failed = $date . '/130000-0000000000000002';
            mkdir($success, 0700, true);
            mkdir($failed, 0700, true);
            file_put_contents($success . '/manifest.json', json_encode([
                'schema' => 1, 'status' => 'success', 'runId' => '120000-0000000000000001',
                'completedAt' => date(DATE_ATOM), 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            file_put_contents($failed . '/manifest.json', json_encode([
                'schema' => 1, 'status' => 'failed', 'runId' => '130000-0000000000000002', 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            ob_start();
            try {
                $code = (new Scheduler($config))->health();
                $out = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            assertSameValue(5, $code);
            assertTrue(str_contains($out, '130000-0000000000000002'));
            assertTrue(str_contains($out, 'failed'));
            assertTrue(str_contains($out, '120000-0000000000000001'));
            $manifest = json_decode((string) file_get_contents($failed . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $manifest['status'] = 'running';
            file_put_contents($failed . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            assertSameValue(0, (new Scheduler($config))->health());
            assertTrue(!is_dir($root . '/logs'));
        } finally {
            removeTree($root);
        }
    },
    'anomaly check passes the first run and a drop that stays at the ratio' => function (): void {
        $root = tempDir();
        try {
            $extra = "anomaly-check = fail\nanomaly-min-percent = 50\n";
            $config = schedulerConfig($root, false, $extra);
            $runner = new BackupFixtureRunner();
            $runner->sourceCount = 1;
            $runner->payloadBytes = 400;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            assertSameValue('ok', onlyManifest($root)['jobs'][0]['anomaly']);
            sleep(1);
            $runner->sourceCount = 2;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            sleep(1);
            $runner->sourceCount = 1;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            $job = newestManifest($root)['jobs'][0];
            assertSameValue('ok', $job['anomaly']);
            assertSameValue('success', newestManifest($root)['status']);
        } finally {
            removeTree($root);
        }
    },
    'anomaly failure keeps the archive and skips restore' => function (): void {
        $root = tempDir();
        try {
            $config = schedulerConfig($root, true, "anomaly-check = fail\nanomaly-min-percent = 50\n");
            $runner = new BackupFixtureRunner();
            $runner->sourceCount = 1;
            $runner->payloadBytes = 400;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            sleep(1);
            $runner->sourceCount = 0;
            $runner->restored = [];
            assertSameValue(1, (new Scheduler($config, $runner))->run());
            $manifest = newestManifest($root);
            assertSameValue('failed', $manifest['status']);
            assertSameValue('success', $manifest['jobs'][0]['archive']);
            assertSameValue('failed', $manifest['jobs'][0]['anomaly']);
            assertSameValue('skipped', $manifest['jobs'][0]['restore']);
            assertTrue(str_contains($manifest['jobs'][0]['error'], 'base tables dropped from 1 to 0'));
            assertSameValue([], $runner->restored);
            assertSameValue(2, count(glob($root . '/sql_storage/*/*/*.sql')));
        } finally {
            removeTree($root);
        }
    },
    'anomaly warning and a changed suffix do not fail the backup' => function (): void {
        $root = tempDir();
        try {
            $runner = new BackupFixtureRunner();
            $runner->payloadBytes = 4000;
            $runner->sourceCount = 4;
            assertSameValue(0, (new Scheduler(schedulerConfig($root, false, "anomaly-check = warn\n"), $runner))->run());
            sleep(1);
            $runner->payloadBytes = 20;
            assertSameValue(0, (new Scheduler(schedulerConfig($root, false, "anomaly-check = warn\n"), $runner))->run());
            $warned = newestManifest($root);
            assertSameValue('success', $warned['status']);
            assertSameValue('warn', $warned['jobs'][0]['anomaly']);
            assertTrue(str_contains($warned['jobs'][0]['anomalyDetail'], 'archived bytes dropped'));
            sleep(1);
            $runner->payloadBytes = 4000;
            $runner->sourceCount = 4;
            assertSameValue(0, (new Scheduler(schedulerConfig($root, false, "anomaly-check = fail\ncompress = true\n"), $runner))->run());
            $compressed = newestManifest($root);
            assertSameValue('success', $compressed['status']);
            assertSameValue('ok', $compressed['jobs'][0]['anomaly']);
            assertTrue(str_ends_with($compressed['jobs'][0]['filename'], '.sql.gz'));
        } finally {
            removeTree($root);
        }
    },
    'a missing table count does not fail when the stored size holds' => function (): void {
        $root = tempDir();
        try {
            $extra = "anomaly-check = fail\n";
            $config = schedulerConfig($root, false, $extra);
            $runner = new BackupFixtureRunner();
            $runner->payloadBytes = 300;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            sleep(1);
            $runner->failSourceCount = true;
            assertSameValue(0, (new Scheduler($config, $runner))->run());
            assertSameValue('ok', newestManifest($root)['jobs'][0]['anomaly']);
            assertSameValue(null, newestManifest($root)['jobs'][0]['tableCount']);
        } finally {
            removeTree($root);
        }
    },
    'health pages only a missing or stale backup and still exits 5 when Slack fails' => function (): void {
        $root = tempDir();
        try {
            $calls = 0;
            $notifier = static function () use (&$calls): bool {
                $calls++;
                return false;
            };
            $config = schedulerConfig($root);
            assertSameValue(5, (new Scheduler($config, null, null, $notifier))->health());
            assertSameValue(1, $calls);
            assertTrue(!is_dir($root . '/logs'));
            $fresh = $root . '/sql_storage/' . date('Ymd') . '/120000-0000000000000009';
            mkdir($fresh, 0700, true);
            file_put_contents($fresh . '/manifest.json', json_encode([
                'schema' => 1, 'status' => 'success', 'runId' => '120000-0000000000000009',
                'completedAt' => date(DATE_ATOM), 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            $calls = 0;
            assertSameValue(0, (new Scheduler($config, null, null, $notifier))->health());
            assertSameValue(0, $calls);
            assertTrue(!is_file($root . '/logs/scheduler.log'));
        } finally {
            removeTree($root);
        }
    },
    'a backup does not prune the mirror and prune-mirror removes only expired successes' => function (): void {
        $root = tempDir();
        $mirror = tempDir();
        try {
            $expired = $mirror . '/20000101/010101-0000000000000001';
            $failed = $mirror . '/20000101/010101-0000000000000002';
            foreach ([$expired => 'success', $failed => 'failed'] as $path => $status) {
                mkdir($path, 0700, true);
                file_put_contents($path . '/dump-001-source-app.sql', 'old SQL');
                $runId = basename($path);
                file_put_contents($path . '/manifest.json', json_encode([
                    'schema' => 1, 'runId' => $runId, 'status' => $status, 'completedAt' => '2000-01-01T00:00:00+09:00',
                    'jobs' => [['filename' => 'dump-001-source-app.sql', 'dump' => 'success', 'archive' => 'success', 'restore' => 'disabled']],
                ], JSON_THROW_ON_ERROR));
            }
            $extra = 'mirror-directory = "' . str_replace('\\', '/', $mirror) . "\"\n";
            $config = schedulerConfig($root, false, $extra);
            assertSameValue(0, (new Scheduler($config, new BackupFixtureRunner()))->run());
            assertTrue(is_dir($expired));
            assertTrue(is_dir($failed));
            assertSameValue(0, (new Scheduler($config))->pruneMirror());
            assertTrue(!is_dir($expired));
            assertTrue(is_dir($failed));
            assertSameValue(2, count(glob($mirror . '/*/*/*.sql')));
            assertTrue(str_contains((string) file_get_contents($root . '/logs/scheduler.log'), 'Pruned the mirror'));
            assertSameValue(1, (new Scheduler(schedulerConfig($root)))->pruneMirror());
        } finally {
            removeTree($root);
            removeTree($mirror);
        }
    },
];
