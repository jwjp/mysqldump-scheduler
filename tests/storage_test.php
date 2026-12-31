<?php

declare(strict_types=1);

use MySQLDumpScheduler\BackupStorage;

function oldBackup(string $root, string $run, string $status = 'success'): string
{
    $path = $root . '/sql_storage/20000101/' . $run;
    mkdir($path, 0700, true);
    file_put_contents($path . '/dump-001-source-app.sql', 'old SQL');
    file_put_contents($path . '/manifest.json', json_encode([
        'schema' => 1, 'runId' => $run, 'status' => $status, 'completedAt' => '2000-01-01T00:00:00+09:00',
        'jobs' => [['filename' => 'dump-001-source-app.sql', 'dump' => 'success', 'archive' => 'success', 'restore' => 'disabled']],
    ], JSON_THROW_ON_ERROR));
    return $path;
}

return [
    'retention deletes only recorded successful expired runs' => function (): void {
        $root = tempDir();
        try {
            $success = oldBackup($root, '010101-0000000000000001');
            $failed = oldBackup($root, '010101-0000000000000002', 'failed');
            $running = oldBackup($root, '010101-0000000000000003', 'running');
            $unknown = oldBackup($root, '010101-0000000000000004');
            file_put_contents($unknown . '/keep.txt', 'unknown file');
            $legacy = $root . '/sql_storage/20000101/dump-old.sql';
            file_put_contents($legacy, 'legacy SQL');
            $storage = new BackupStorage($root);
            $current = $storage->begin();
            $storage->prune(30);
            assertTrue(!is_dir($success));
            foreach ([$failed, $running, $unknown, $current] as $preserved) { assertTrue(is_dir($preserved)); }
            assertTrue(is_file($legacy));
        } finally {
            removeTree($root);
        }
    },
    'retention preserves malformed manifests and unrecognized directories' => function (): void {
        $root = tempDir();
        try {
            $broken = oldBackup($root, '010101-0000000000000001');
            file_put_contents($broken . '/manifest.json', '{');
            $traversal = oldBackup($root, '010101-0000000000000002');
            $manifest = json_decode(file_get_contents($traversal . '/manifest.json'), true);
            $manifest['jobs'][0]['filename'] = '../outside.sql';
            file_put_contents($traversal . '/manifest.json', json_encode($manifest));
            $storage = new BackupStorage($root);
            $storage->begin();
            $storage->prune(30);
            assertTrue(is_file($broken . '/dump-001-source-app.sql'));
            assertTrue(is_file($traversal . '/dump-001-source-app.sql'));
        } finally {
            removeTree($root);
        }
    },
    'storage refuses path traversal and archive replacement' => function (): void {
        $root = tempDir();
        try {
            $storage = new BackupStorage($root);
            $storage->begin();
            assertThrows(fn() => $storage->path('../outside.sql'), 'Invalid');
            $filename = 'dump-001-source-app.sql';
            $path = $storage->path($filename);
            file_put_contents($path, 'good backup');
            file_put_contents($path . '.partial', 'replacement');
            assertThrows(fn() => $storage->publish($filename), 'Cannot publish');
            assertSameValue('good backup', file_get_contents($path));
            assertSameValue('replacement', file_get_contents($path . '.partial'));
        } finally {
            removeTree($root);
        }
    },
    'storage refuses files masquerading as storage directories' => function (): void {
        $root = tempDir();
        try {
            file_put_contents($root . '/sql_storage', 'preserve this file');
            assertThrows(fn() => (new BackupStorage($root))->begin(), 'real directory');
            assertSameValue('preserve this file', file_get_contents($root . '/sql_storage'));
        } finally {
            removeTree($root);
        }
    },
    'storage compresses a dump, checks it, and deletes only its temporary SQL' => function (): void {
        $root = tempDir();
        try {
            $storage = new BackupStorage($root);
            $storage->begin();
            $filename = 'dump-001-source-app.sql.gz';
            $sql = "-- fixture\nSELECT 1;\n";
            file_put_contents($storage->dumpPartial($filename), $sql);
            $archived = $storage->publish($filename);
            assertTrue(str_ends_with($archived, '.sql.gz'));
            assertSameValue("\x1f\x8b", substr((string) file_get_contents($archived), 0, 2));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.sql'));
            $plain = $storage->readableSql($filename);
            assertSameValue($sql, file_get_contents($plain));
            $storage->releaseRead($plain);
            assertTrue(!is_file($plain));
            $storage->releaseRead($archived);
            assertTrue(is_file($archived));
        } finally {
            removeTree($root);
        }
    },
    'retention deletes expired compressed runs and verify reports checksum state' => function (): void {
        $root = tempDir();
        try {
            $run = $root . '/sql_storage/20000101/010101-000000000000000a';
            mkdir($run, 0700, true);
            $body = 'compressed-looking-bytes';
            file_put_contents($run . '/dump-001-source-app.sql.gz', $body);
            $hash = hash('sha256', $body);
            file_put_contents($run . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '010101-000000000000000a', 'status' => 'success',
                'completedAt' => '2000-01-01T00:00:00+09:00',
                'jobs' => [['filename' => 'dump-001-source-app.sql.gz', 'dump' => 'success', 'archive' => 'success', 'restore' => 'disabled', 'sha256' => $hash, 'bytes' => strlen($body)]],
            ], JSON_THROW_ON_ERROR));
            $storage = new BackupStorage($root);
            $verified = $storage->verify();
            assertSameValue('ok', $verified[0]['result']);
            $rows = $storage->summaries();
            assertSameValue('success', $rows[0]['status']);
            assertSameValue(strlen($body), $rows[0]['bytes']);
            file_put_contents($run . '/dump-001-source-app.sql.gz', $body . 'x');
            assertSameValue('mismatch', $storage->verify()[0]['result']);
            file_put_contents($run . '/dump-001-source-app.sql.gz', $body);
            $storage->begin();
            $storage->prune(30);
            assertTrue(!is_dir($run));
        } finally {
            removeTree($root);
        }
    },
    'mirror removes a destination whose checksum does not match' => function (): void {
        $root = tempDir();
        $mirror = tempDir();
        try {
            $storage = new BackupStorage($root);
            $storage->begin();
            $filename = 'dump-001-source-app.sql';
            file_put_contents($storage->dumpPartial($filename), 'SELECT 1;');
            $storage->publish($filename);
            assertThrows(fn() => $storage->mirrorRun($mirror, [
                'jobs' => [['filename' => $filename, 'archive' => 'success', 'sha256' => str_repeat('ab', 32)]],
            ]), 'checksum');
            assertSameValue([], array_values(array_diff(scandir($mirror), ['.', '..'])));
        } finally {
            removeTree($root);
            removeTree($mirror);
        }
    },
    'storage encrypts ciphertext, decrypts it for restore, and can prune it' => function (): void {
        $root = tempDir();
        try {
            $key = random_bytes(32);
            $storage = new BackupStorage($root);
            $storage->begin();
            $filename = 'dump-001-source-app.sql.enc';
            $sql = "-- fixture\nSELECT 1;\n";
            file_put_contents($storage->dumpPartial($filename), $sql);
            $archived = $storage->publish($filename, $key);
            assertSameValue('MDS1', substr((string) file_get_contents($archived), 0, 4));
            assertSameValue([], glob($root . '/sql_storage/*/*/*.sql'));
            $plain = $storage->readableSql($filename, $key);
            assertSameValue($sql, file_get_contents($plain));
            $storage->releaseRead($plain);
            assertTrue(!is_file($plain));
            $tampered = (string) file_get_contents($archived);
            $tampered[strlen($tampered) - 1] = $tampered[strlen($tampered) - 1] === 'A' ? 'B' : 'A';
            file_put_contents($archived, $tampered);
            assertThrows(fn() => $storage->readableSql($filename, $key), 'authentication');
        } finally {
            removeTree($root);
        }
    },
    'retention deletes an expired encrypted run' => function (): void {
        $root = tempDir();
        try {
            $run = $root . '/sql_storage/20000101/010101-000000000000000b';
            mkdir($run, 0700, true);
            $body = 'ciphertext';
            file_put_contents($run . '/dump-001-source-app.sql.enc', $body);
            file_put_contents($run . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '010101-000000000000000b', 'status' => 'success',
                'completedAt' => '2000-01-01T00:00:00+09:00',
                'jobs' => [['filename' => 'dump-001-source-app.sql.enc', 'dump' => 'success', 'archive' => 'success', 'restore' => 'disabled']],
            ], JSON_THROW_ON_ERROR));
            $storage = new BackupStorage($root);
            $storage->begin();
            $storage->prune(30);
            assertTrue(!is_dir($run));
        } finally {
            removeTree($root);
        }
    },
    'verify authenticates ciphertext only when a key is supplied' => function (): void {
        $root = tempDir();
        try {
            $key = random_bytes(32);
            $storage = new BackupStorage($root);
            $storage->begin();
            $plainName = 'dump-001-source-app.sql.enc';
            $gzipName = 'dump-002-source-app.sql.gz.enc';
            $sql = "-- fixture\nSELECT 1;\n";
            file_put_contents($storage->dumpPartial($plainName), $sql);
            $storage->publish($plainName, $key);
            file_put_contents($storage->compressedPartial($gzipName), gzencode($sql, 6));
            $storage->publish($gzipName, $key);
            $run = glob($root . '/sql_storage/*/*', GLOB_ONLYDIR)[0];
            $jobs = [];
            foreach ([$plainName, $gzipName] as $filename) {
                $body = (string) file_get_contents($run . '/' . $filename);
                $jobs[] = ['filename' => $filename, 'archive' => 'success', 'sha256' => hash('sha256', $body)];
            }
            file_put_contents($run . '/manifest.json', json_encode(['jobs' => $jobs], JSON_THROW_ON_ERROR));
            $byName = [];
            foreach ($storage->verify(null) as $row) {
                $byName[$row['filename']] = $row['result'];
            }
            assertSameValue('ok', $byName[$plainName]);
            assertSameValue('ok', $byName[$gzipName]);
            foreach ($storage->verify($key) as $row) {
                assertSameValue('ok', $row['result']);
            }
            $wrong = [];
            foreach ($storage->verify(random_bytes(32)) as $row) {
                $wrong[$row['filename']] = $row['result'];
            }
            assertSameValue('auth', $wrong[$plainName]);
            assertSameValue('auth', $wrong[$gzipName]);
            foreach (scandir($run) as $entry) {
                assertTrue(!str_starts_with($entry, '.verify-') && !str_ends_with($entry, '.sql') && !str_ends_with($entry, '.sql.gz'));
            }
            $archived = $run . '/' . $plainName;
            $body = (string) file_get_contents($archived);
            $body[strlen($body) - 1] = $body[strlen($body) - 1] === 'A' ? 'B' : 'A';
            file_put_contents($archived, $body);
            $tampered = [];
            foreach ($storage->verify($key) as $row) {
                $tampered[$row['filename']] = $row['result'];
            }
            assertSameValue('mismatch', $tampered[$plainName]);
            assertSameValue('ok', $tampered[$gzipName]);
        } finally {
            removeTree($root);
        }
    },
    'mirror retention deletes only expired successful copies' => function (): void {
        $mirror = tempDir();
        $idle = tempDir();
        try {
            $success = $mirror . '/20000101/010101-0000000000000001';
            $failed = $mirror . '/20000101/010101-0000000000000002';
            $unknown = $mirror . '/notes';
            mkdir($success, 0700, true);
            mkdir($failed, 0700, true);
            mkdir($unknown, 0700, true);
            file_put_contents($unknown . '/keep.txt', 'keep');
            foreach ([$success => 'success', $failed => 'failed'] as $path => $status) {
                file_put_contents($path . '/dump-001-source-app.sql', 'old SQL');
                file_put_contents($path . '/manifest.json', json_encode([
                    'schema' => 1, 'runId' => basename($path), 'status' => $status, 'completedAt' => '2000-01-01T00:00:00+09:00',
                    'jobs' => [['filename' => 'dump-001-source-app.sql', 'dump' => 'success', 'archive' => 'success', 'restore' => 'disabled']],
                ], JSON_THROW_ON_ERROR));
            }
            $removed = (new BackupStorage($idle))->pruneAt($mirror, 30);
            assertSameValue(1, $removed);
            assertTrue(!is_dir($success));
            assertTrue(is_dir($failed));
            assertTrue(is_file($unknown . '/keep.txt'));
            assertSameValue(0, (new BackupStorage($idle))->pruneAt($mirror, 30));
        } finally {
            removeTree($mirror);
            removeTree($idle);
        }
    },
    'prune-failed removes expired failed residue and keeps successes' => function (): void {
        $root = tempDir();
        $idle = tempDir();
        try {
            $failed = $root . '/sql_storage/20000101/010101-0000000000000001';
            mkdir($failed, 0700, true);
            file_put_contents($failed . '/dump-001-source-app.sql.partial', 'partial');
            file_put_contents($failed . '/.preflight-' . str_repeat('a', 16) . '.sql', 'preflight');
            file_put_contents($failed . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '010101-0000000000000001', 'status' => 'failed',
                'jobs' => [['filename' => 'dump-001-source-app.sql']],
            ], JSON_THROW_ON_ERROR));
            $running = $root . '/sql_storage/20000101/010101-0000000000000002';
            mkdir($running, 0700, true);
            file_put_contents($running . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '010101-0000000000000002', 'status' => 'running', 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            $today = $root . '/sql_storage/' . date('Ymd') . '/120000-0000000000000003';
            mkdir($today, 0700, true);
            file_put_contents($today . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '120000-0000000000000003', 'status' => 'failed', 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            $success = oldBackup($root, '010101-0000000000000004');
            $kept = $root . '/sql_storage/20000101/010101-0000000000000005';
            mkdir($kept, 0700, true);
            file_put_contents($kept . '/keep.txt', 'keep');
            file_put_contents($kept . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '010101-0000000000000005', 'status' => 'failed', 'jobs' => [],
            ], JSON_THROW_ON_ERROR));
            $broken = $root . '/sql_storage/20000101/010101-0000000000000006';
            mkdir($broken, 0700, true);
            file_put_contents($broken . '/manifest.json', '{');
            $badName = $root . '/sql_storage/20000101/010101-0000000000000007';
            mkdir($badName, 0700, true);
            file_put_contents($badName . '/manifest.json', json_encode([
                'schema' => 1, 'runId' => '010101-0000000000000007', 'status' => 'failed',
                'jobs' => [['filename' => 'not-a-dump.sql']],
            ], JSON_THROW_ON_ERROR));
            $storage = new BackupStorage($root);
            assertSameValue(2, $storage->pruneFailed(30));
            assertTrue(!is_dir($failed));
            assertTrue(!is_dir($running));
            assertTrue(is_dir($today));
            assertTrue(is_dir($success));
            assertTrue(is_file($kept . '/keep.txt'));
            assertTrue(is_file($broken . '/manifest.json'));
            assertTrue(is_file($badName . '/manifest.json'));
            assertSameValue(0, $storage->pruneFailed(30));
            assertSameValue(0, (new BackupStorage($idle))->pruneFailed(30));
            assertTrue(!is_dir($idle . '/sql_storage'));
        } finally {
            removeTree($root);
            removeTree($idle);
        }
    },
];
