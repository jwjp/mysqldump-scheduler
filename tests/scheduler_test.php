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
    public bool $sameServer = false;
    public bool $emptyDump = false;
    public bool $failVersion = false;
    public string $diagnostic = '';
    public string $restoredSql = '';
    public array $calls = [];

    public function run(array $arguments, array $connection, ?string $inputFile = null, int $timeoutSeconds = 3600): array
    {
        $this->calls[] = ['arguments' => $arguments, 'inputFile' => $inputFile];
        if (in_array('--execute=SELECT @@server_uuid', $arguments, true)) {
            $uuid = ($this->sameServer || $connection['host'] === '127.0.0.1')
                ? '11111111-1111-1111-1111-111111111111' : '22222222-2222-2222-2222-222222222222';
            return ['exitCode' => 0, 'stdout' => $uuid . "\n", 'stderr' => ''];
        }
        if (in_array('--execute=SELECT @@version', $arguments, true)) {
            if ($this->failVersion) {
                return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'cannot connect with backup-secret'];
            }
            return ['exitCode' => 0, 'stdout' => "8.0.36-fixture\n", 'stderr' => ''];
        }
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--result-file=')) {
                file_put_contents(substr($argument, strlen('--result-file=')), $this->emptyDump ? '' : "-- fixture SQL; no real database is contacted\nSELECT 1;\n");
                return ['exitCode' => $this->dumpExit, 'stdout' => '', 'stderr' => $this->diagnostic];
            }
        }
        assertTrue($inputFile !== null && str_ends_with($inputFile, '.sql'), 'Only published SQL may be restored.');
        assertTrue(is_file($inputFile) && filesize($inputFile) > 0, 'Restore must read the archived file.');
        $this->restoredSql = (string) file_get_contents($inputFile);
        return ['exitCode' => $this->restoreExit, 'stdout' => '', 'stderr' => $this->diagnostic];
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

function backupCalls(BackupFixtureRunner $runner): array
{
    return array_values(array_filter($runner->calls, static fn(array $call): bool => !in_array('--execute=SELECT @@server_uuid', $call['arguments'], true)));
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
            }
            $argv = $runner->calls[0]['arguments'];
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
                public function publish(string $filename): string { throw new RuntimeException('simulated archive failure'); }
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
            assertSameValue(1, (new Scheduler(schedulerConfig($root), new BackupFixtureRunner(), null, $notifier))->run());
            assertSameValue(2, $notifications);
            assertSameValue('failed', onlyManifest($root)['notifications']);
            assertSameValue('success', onlyManifest($root)['jobs'][0]['archive']);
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
];
