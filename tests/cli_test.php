<?php

declare(strict_types=1);

function runCliFixture(array $arguments, string $cwd): array
{
    $stdout = tmpfile();
    $stderr = tmpfile();
    try {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/MySQLDump.php', ...$arguments],
            [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'rb'], 1 => $stdout, 2 => $stderr],
            $pipes, $cwd, null, ['bypass_shell' => true]);
        assertTrue(is_resource($process));
        $code = proc_close($process);
        rewind($stdout);
        rewind($stderr);
        return [$code, stream_get_contents($stdout), stream_get_contents($stderr)];
    } finally {
        fclose($stdout);
        fclose($stderr);
    }
}

return [
    'CLI check accepts space paths from another working directory without side effects' => function (): void {
        $root = tempDir();
        try {
            $configPath = $root . '/config with spaces';
            mkdir($configPath);
            copy(dirname(__DIR__) . '/database.ini.example', $configPath . '/database.ini');
            copy(dirname(__DIR__) . '/settings.ini.example', $configPath . '/settings.ini');
            [$code, $out, $err] = runCliFixture(['--config-dir=' . $configPath, '--check'], $root);
            assertSameValue(0, $code);
            assertSameValue('', $err);
            assertTrue(str_contains($out, 'restore disabled'));
            assertSameValue(['database.ini', 'settings.ini'], array_values(array_diff(scandir($configPath), ['.', '..'])));
        } finally {
            removeTree($root);
        }
    },
    'CLI configuration and usage failures return distinct nonzero exit codes' => function (): void {
        $root = tempDir();
        try {
            [$code, $out, $err] = runCliFixture(['--config-dir=' . $root, '--check'], $root);
            assertSameValue(1, $code);
            assertTrue(str_contains($err, 'settings.ini'));
            [$code] = runCliFixture(['--invalid'], $root);
            assertSameValue(2, $code);
            [$code, $out, $err] = runCliFixture(['--help'], $root);
            assertSameValue(0, $code);
            assertTrue(str_contains($out, '--check'));
            assertTrue(str_contains($out, '--verify'));
            assertSameValue('', $err);
            [$code] = runCliFixture(['--list', '--probe'], $root);
            assertSameValue(2, $code);
            [$code] = runCliFixture(['--only=../secret'], $root);
            assertSameValue(2, $code);
        } finally {
            removeTree($root);
        }
    },
    'CLI lists and verifies archives without reading configuration' => function (): void {
        $root = tempDir();
        try {
            file_put_contents($root . '/settings.ini', "this is not valid ini [\n");
            [$code, $out] = runCliFixture(['--config-dir=' . $root, '--list'], $root);
            assertSameValue(0, $code);
            assertTrue(str_contains($out, 'No backup runs found.'));
            $run = $root . '/sql_storage/20000101/010101-0000000000000001';
            mkdir($run, 0700, true);
            $body = 'SELECT 1;';
            file_put_contents($run . '/dump-001-source-app.sql', $body);
            file_put_contents($run . '/manifest.json', json_encode([
                'schema' => 1, 'status' => 'success', 'runId' => '010101-0000000000000001',
                'completedAt' => '2000-01-01T00:00:00+09:00', 'elapsedSeconds' => 3,
                'jobs' => [['filename' => 'dump-001-source-app.sql', 'dump' => 'success', 'archive' => 'success', 'restore' => 'disabled', 'bytes' => strlen($body), 'sha256' => hash('sha256', $body)]],
            ], JSON_THROW_ON_ERROR));
            [$code, $out] = runCliFixture(['--config-dir=' . $root, '--verify'], $root);
            assertSameValue(0, $code);
            assertTrue(str_contains($out, 'ok'));
            assertTrue(str_contains($out, 'Encryption was not checked'));
            [$code, $out] = runCliFixture(['--config-dir=' . $root, '--list'], $root);
            assertSameValue(0, $code);
            assertTrue(str_contains($out, '010101-0000000000000001'));
            assertTrue(str_contains($out, 'success'));
            file_put_contents($run . '/dump-001-source-app.sql', $body . 'changed');
            [$code, $out] = runCliFixture(['--config-dir=' . $root, '--verify'], $root);
            assertSameValue(1, $code);
            assertTrue(str_contains($out, 'mismatch'));
        } finally {
            removeTree($root);
        }
    },
    'CLI check can limit the reported databases to one selector' => function (): void {
        $root = tempDir();
        try {
            $configPath = $root . '/config';
            mkdir($configPath);
            copy(dirname(__DIR__) . '/database.ini.example', $configPath . '/database.ini');
            copy(dirname(__DIR__) . '/settings.ini.example', $configPath . '/settings.ini');
            [$code, $out, $err] = runCliFixture(['--config-dir=' . $configPath, '--check', '--only=source01/app'], $root);
            assertSameValue(0, $code);
            assertSameValue('', $err);
            assertTrue(str_contains($out, '1 database(s)'));
            [$code] = runCliFixture(['--config-dir=' . $configPath, '--check', '--only=source01/missing'], $root);
            assertSameValue(2, $code);
            [$code] = runCliFixture(['--config-dir=' . $configPath, '--list', '--only=source01'], $root);
            assertSameValue(2, $code);
        } finally {
            removeTree($root);
        }
    },
    'CLI health and restore-run reject bad arguments without taking a backup' => function (): void {
        $root = tempDir();
        try {
            [$code] = runCliFixture(['--health', '--probe'], $root);
            assertSameValue(2, $code);
            [$code, , $err] = runCliFixture(['--config-dir=' . $root, '--restore-run=not-a-run'], $root);
            assertSameValue(2, $code);
            assertTrue(str_contains($err, '--restore-run'));
            [$code] = runCliFixture(['--config-dir=' . $root, '--health', '--only=source01'], $root);
            assertSameValue(2, $code);
            file_put_contents($root . '/settings.ini', "slack-url = \"\"\n");
            file_put_contents($root . '/database.ini', "[primary]\nhost = db.example.test\nusername = backup\npassword = secret\ndatabase[] = app\n");
            [$code, $out] = runCliFixture(['--config-dir=' . $root, '--health'], $root);
            assertSameValue(5, $code);
            assertTrue(str_contains($out, 'no successful backup'));
            assertTrue(!is_dir($root . '/logs'));
            assertTrue(!is_dir($root . '/sql_storage'));
            [$code] = runCliFixture(['--prune-mirror', '--health'], $root);
            assertSameValue(2, $code);
            [$code] = runCliFixture(['--prune-failed', '--health'], $root);
            assertSameValue(2, $code);
            [$code] = runCliFixture(['--prune-failed', '--only=primary'], $root);
            assertSameValue(2, $code);
            [$code] = runCliFixture(['--config-dir=' . $root, '--prune-mirror', '--only=primary'], $root);
            assertSameValue(2, $code);
            [$code, , $err] = runCliFixture(['--config-dir=' . $root, '--prune-mirror'], $root);
            assertSameValue(1, $code);
            assertTrue(str_contains($err, 'mirror-directory'));
        } finally {
            removeTree($root);
        }
    },
    'CLI prune-failed removes nothing when storage is absent' => function (): void {
        $root = tempDir();
        try {
            file_put_contents($root . '/settings.ini', "slack-url = \"\"\n");
            file_put_contents($root . '/database.ini', "[primary]\nhost = db.example.test\nusername = backup\npassword = secret\ndatabase[] = app\n");
            [$code, , $err] = runCliFixture(['--config-dir=' . $root, '--prune-failed'], $root);
            assertSameValue(0, $code);
            assertSameValue('', $err);
            assertTrue(!is_dir($root . '/sql_storage'));
            assertTrue(str_contains((string) file_get_contents($root . '/logs/scheduler.log'), 'Pruned failed backups; removed 0 run(s).'));
        } finally {
            removeTree($root);
        }
    },
    'CLI verify decrypts when encryption is configured and reports a wrong key' => function (): void {
        $root = tempDir();
        try {
            $key = random_bytes(32);
            file_put_contents($root . '/archive.key', $key);
            file_put_contents($root . '/settings.ini', "slack-url = \"\"\nencrypt = true\nencrypt-key-file = archive.key\n");
            file_put_contents($root . '/database.ini', "[primary]\nhost = db.example.test\nusername = backup\npassword = secret\ndatabase[] = app\n");
            $storage = new MySQLDumpScheduler\BackupStorage($root);
            $storage->begin();
            $filename = 'dump-001-primary-app.sql.enc';
            file_put_contents($storage->dumpPartial($filename), "SELECT 1;\n");
            $archived = $storage->publish($filename, $key);
            $run = dirname($archived);
            file_put_contents($run . '/manifest.json', json_encode([
                'jobs' => [['filename' => $filename, 'archive' => 'success', 'sha256' => hash_file('sha256', $archived)]],
            ], JSON_THROW_ON_ERROR));
            [$code, $out, $err] = runCliFixture(['--config-dir=' . $root, '--verify'], $root);
            assertSameValue(0, $code);
            assertSameValue('', $err);
            assertTrue(str_contains($out, 'ok'));
            assertTrue(!str_contains($out, 'Encryption was not checked'));
            file_put_contents($root . '/archive.key', random_bytes(32));
            [$code, $out] = runCliFixture(['--config-dir=' . $root, '--verify'], $root);
            assertSameValue(1, $code);
            assertTrue(str_contains($out, 'auth'));
            foreach (scandir($run) as $entry) {
                assertTrue(!str_starts_with($entry, '.verify-'));
            }
        } finally {
            removeTree($root);
        }
    },
];
