<?php

declare(strict_types=1);

namespace MySQLDumpScheduler;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/ArchiveCrypto.php';

class BackupStorage
{
    private const DUMP_NAME = '/^dump-[0-9]+-[A-Za-z0-9_$-]+\.sql(?:\.gz)?(?:\.enc)?$/D';
    private const FAILED_RESIDUE = '/^(?:manifest\.json|dump-[0-9]+-[A-Za-z0-9_$-]+\.sql(?:\.gz)?(?:\.enc)?(?:\.partial)?|\.preflight-[a-f0-9]{16}\.sql|\.(?:restore|verify)-[a-f0-9]{16}\.sql(?:\.gz)?)$/D';

    private string $basePath;
    private ?string $runPath = null;

    public function __construct(private readonly string $rootPath)
    {
        $this->basePath = $rootPath . '/sql_storage';
    }

    public function begin(): string
    {
        self::ensureDirectory($this->basePath, $this->rootPath);
        $datePath = $this->basePath . '/' . date('Ymd');
        self::ensureDirectory($datePath, $this->basePath);
        $this->runPath = $datePath . '/' . date('His') . '-' . bin2hex(random_bytes(8));
        if (!mkdir($this->runPath, 0700)) {
            throw new RuntimeException('Cannot create a unique backup directory.');
        }
        return $this->runPath;
    }

    public function path(string $filename): string
    {
        if ($this->runPath === null || !preg_match(self::DUMP_NAME, $filename)) {
            throw new RuntimeException('Invalid backup filename or uninitialized storage.');
        }
        return $this->runPath . '/' . $filename;
    }

    /** Plain SQL partial. Streaming gzip writes compressedPartial() directly and skips this file. */
    public function dumpPartial(string $filename): string
    {
        return $this->path($this->plainName($filename)) . '.partial';
    }

    /** Gzip bytes before encryption, named like the stored .sql.gz plus .partial. */
    public function compressedPartial(string $filename): string
    {
        $gzipName = str_ends_with($filename, '.enc') ? substr($filename, 0, -4) : $filename;
        if (!str_ends_with($gzipName, '.sql.gz')) {
            throw new RuntimeException('Streaming compression requires a gzip archive name.');
        }
        return $this->path($gzipName) . '.partial';
    }

    public function preflightFile(): string
    {
        if ($this->runPath === null) {
            throw new RuntimeException('Backup storage is not initialized.');
        }
        return $this->runPath . '/.preflight-' . bin2hex(random_bytes(8)) . '.sql';
    }

    public function temporarySql(): string
    {
        if ($this->runPath === null) {
            throw new RuntimeException('Backup storage is not initialized.');
        }
        $path = $this->runPath . '/.restore-' . bin2hex(random_bytes(8)) . '.sql';
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create a temporary SQL file.');
        }
        fclose($handle);
        return $path;
    }

    /** @return array<string, mixed> */
    public function openRun(string $runId): array
    {
        if (!preg_match('/^[0-9]{6}-[a-f0-9]{16}$/D', $runId)) {
            throw new InvalidArgumentException('The run id must be HHMMSS plus 16 hex characters.');
        }
        $matches = [];
        foreach ($this->runDirectories() as $run) {
            if ($run['runId'] === $runId) {
                $matches[] = $run;
            }
        }
        if (count($matches) !== 1) {
            throw new RuntimeException(count($matches) === 0 ? 'No backup run matches that id.' : 'More than one backup run matches that id.');
        }
        $run = $matches[0];
        if ($run['manifest'] === null) {
            throw new RuntimeException($run['error'] ?? 'The backup manifest is unreadable.');
        }
        $this->runPath = $run['path'];
        return $run['manifest'];
    }

    public function assertNoPartials(): void
    {
        if ($this->runPath === null) {
            throw new RuntimeException('Backup storage is not initialized.');
        }
        foreach ($this->entries($this->runPath) as $entry) {
            if (str_ends_with($entry, '.partial')) {
                throw new RuntimeException('Refusing to restore a run that still contains a partial file.');
            }
        }
    }

    public function publish(string $filename, ?string $key = null): string
    {
        $destination = $this->path($filename);
        $encrypted = str_ends_with($filename, '.enc');
        $compressed = str_contains($filename, '.sql.gz');
        if ($encrypted && ($key === null || strlen($key) !== 32)) {
            throw new RuntimeException('Encryption requires a 32-byte key.');
        }
        $plainPartial = $this->path($this->plainName($filename)) . '.partial';
        $gzipPartial = $compressed ? $this->compressedPartial($filename) : null;
        if ($compressed && $gzipPartial !== null && $this->occupiedFile($gzipPartial)) {
            $this->assertGzipIntact($gzipPartial);
            $this->discardPlainPartial($plainPartial);
            $source = $gzipPartial;
        } elseif ($compressed && $gzipPartial !== null) {
            if (!$this->occupiedFile($plainPartial)) {
                throw new RuntimeException('The dump is missing or empty; it was not archived.');
            }
            try {
                $this->writeGzip($plainPartial, $gzipPartial);
                $this->assertGzipIntact($gzipPartial);
            } catch (Throwable $error) {
                $this->discardFile($gzipPartial);
                throw $error;
            }
            if (!unlink($plainPartial)) {
                $this->discardFile($gzipPartial);
                throw new RuntimeException('Cannot remove the uncompressed dump after compression.');
            }
            $source = $gzipPartial;
        } else {
            if (!$this->occupiedFile($plainPartial)) {
                throw new RuntimeException('The dump is missing or empty; it was not archived.');
            }
            $source = $plainPartial;
        }

        if (!$encrypted) {
            $this->moveIntoPlace($source, $destination);
            return $destination;
        }
        $encryptedPartial = $destination . '.partial';
        try {
            ArchiveCrypto::encryptFile($source, $encryptedPartial, $key);
        } catch (Throwable $error) {
            $this->discardFile($encryptedPartial);
            throw $error;
        }
        if (!unlink($source)) {
            $this->discardFile($encryptedPartial);
            throw new RuntimeException('Cannot remove the unencrypted dump after encryption.');
        }
        $this->moveIntoPlace($encryptedPartial, $destination);
        return $destination;
    }

    /**
     * Plain SQL path for mysql to read. Compressed archives are inflated inside the run directory
     * and must be passed to releaseRead afterwards. The archived file itself is never removed here.
     */
    public function readableSql(string $filename, ?string $key = null): string
    {
        $archived = $this->path($filename);
        clearstatcache(true, $archived);
        if (is_link($archived) || !is_file($archived) || filesize($archived) === 0) {
            throw new RuntimeException('The archived dump is missing.');
        }
        $work = $archived;
        $cleanup = [];
        try {
            if (str_ends_with($filename, '.enc')) {
                if ($key === null || strlen($key) !== 32) {
                    throw new RuntimeException('Decryption requires a 32-byte key.');
                }
                $inner = $this->runPath . '/.restore-' . bin2hex(random_bytes(8)) . (str_contains($filename, '.sql.gz.enc') ? '.sql.gz' : '.sql');
                ArchiveCrypto::decryptFile($work, $inner, $key);
                if (!str_ends_with($inner, '.gz')) {
                    return $inner;
                }
                $work = $inner;
                $cleanup[] = $inner;
            }
            if (!str_contains($filename, '.sql.gz')) {
                return $work;
            }
            $temporary = $this->inflateGzip($work);
            foreach ($cleanup as $file) {
                if (is_file($file) && !is_link($file) && !unlink($file)) {
                    $this->discardFile($temporary);
                    throw new RuntimeException('Cannot remove a temporary decrypted dump.');
                }
            }
            return $temporary;
        } catch (Throwable $error) {
            foreach ($cleanup as $file) {
                $this->discardFile($file);
            }
            throw $error;
        }
    }

    public function releaseRead(string $path): void
    {
        if ($this->runPath === null) {
            return;
        }
        $name = basename(str_replace('\\', '/', $path));
        if (!preg_match('/^\.restore-[a-f0-9]{16}\.sql$/D', $name)) {
            return;
        }
        $candidate = $this->runPath . '/' . $name;
        if (is_link($candidate)) {
            throw new RuntimeException('Refusing a linked temporary SQL file.');
        }
        if (is_file($candidate) && !unlink($candidate)) {
            throw new RuntimeException('Cannot remove a temporary restored SQL file.');
        }
    }

    public function saveManifest(array $manifest): void
    {
        if ($this->runPath === null) {
            throw new RuntimeException('Backup storage is not initialized.');
        }
        $this->writeManifestAt($this->runPath, $manifest);
    }

    /** Copy archived dumps, then the manifest. A failure removes the new mirror directory. */
    public function mirrorRun(string $mirrorRoot, array $manifest): void
    {
        $destination = $this->createMirrorDestination($mirrorRoot);
        $created = $destination;
        try {
            $jobs = $manifest['jobs'] ?? null;
            if (!is_array($jobs) || $jobs === []) {
                throw new RuntimeException('Cannot mirror a backup without jobs.');
            }
            foreach ($jobs as $job) {
                if (!is_array($job) || ($job['archive'] ?? '') !== 'success') {
                    throw new RuntimeException('Cannot mirror a backup that did not archive every database.');
                }
                $filename = $job['filename'] ?? '';
                $hash = $job['sha256'] ?? '';
                if (!is_string($filename) || !preg_match(self::DUMP_NAME, $filename) || !is_string($hash)) {
                    throw new RuntimeException('Cannot mirror an invalid backup filename.');
                }
                $this->copyVerified($this->runPath . '/' . $filename, $destination . '/' . $filename, $hash);
            }
            $this->writeManifestAt($destination, $manifest);
        } catch (Throwable $error) {
            try {
                $this->removeOwnedDirectory($created, dirname($created));
                $datePath = dirname($created);
                $resolvedRoot = realpath($mirrorRoot);
                if ($resolvedRoot !== false && $this->isDirectDirectory($datePath, $resolvedRoot) && $this->entries($datePath) === []) {
                    @rmdir($datePath);
                }
            } catch (Throwable) {
                // The original mirror failure is the one the operator needs to see.
            }
            throw $error;
        }
    }

    public function replaceMirrorManifest(string $mirrorRoot, array $manifest): void
    {
        $this->writeManifestAt($this->mirrorDestination($mirrorRoot), $manifest);
    }

    /** @return list<array{date: string, runId: string, status: string, jobs: int, succeeded: int, bytes: int, elapsedSeconds: ?int, completedAt: ?string}> */
    public function summaries(): array
    {
        $rows = [];
        foreach ($this->runDirectories() as $run) {
            $manifest = $run['manifest'];
            if ($manifest === null) {
                $rows[] = [
                    'date' => $run['date'], 'runId' => $run['runId'], 'status' => 'unreadable',
                    'jobs' => 0, 'succeeded' => 0, 'bytes' => 0, 'elapsedSeconds' => null, 'completedAt' => null,
                ];
                continue;
            }
            $jobs = is_array($manifest['jobs'] ?? null) ? $manifest['jobs'] : [];
            $bytes = 0;
            $succeeded = 0;
            foreach ($jobs as $job) {
                if (!is_array($job)) {
                    continue;
                }
                if (is_int($job['bytes'] ?? null) && $job['bytes'] > 0) {
                    $bytes += $job['bytes'];
                }
                if (($job['dump'] ?? '') === 'success' && ($job['archive'] ?? '') === 'success'
                    && in_array($job['restore'] ?? '', ['success', 'disabled'], true)) {
                    $succeeded++;
                }
            }
            $rows[] = [
                'date' => $run['date'],
                'runId' => $run['runId'],
                'status' => is_string($manifest['status'] ?? null) ? $manifest['status'] : 'unknown',
                'jobs' => count($jobs),
                'succeeded' => $succeeded,
                'bytes' => $bytes,
                'elapsedSeconds' => is_int($manifest['elapsedSeconds'] ?? null) ? $manifest['elapsedSeconds'] : null,
                'completedAt' => is_string($manifest['completedAt'] ?? null) ? $manifest['completedAt'] : null,
            ];
        }
        usort($rows, static fn(array $left, array $right): int => [$right['date'], $right['runId']] <=> [$left['date'], $left['runId']]);
        return $rows;
    }

    /**
     * Newest successful archive for each source and database, excluding one run.
     *
     * @return array<string, array{filename: string, tableCount: ?int, bytes: ?int}>
     */
    public function baselines(string $excludeRunId): array
    {
        $runs = $this->runDirectories();
        usort($runs, static fn(array $left, array $right): int => [$right['date'], $right['runId']] <=> [$left['date'], $left['runId']]);
        $found = [];
        foreach ($runs as $run) {
            if ($run['runId'] === $excludeRunId || !is_array($run['manifest'])) {
                continue;
            }
            $manifest = $run['manifest'];
            if (($manifest['status'] ?? null) !== 'success' || !is_array($manifest['jobs'] ?? null)) {
                continue;
            }
            foreach ($manifest['jobs'] as $job) {
                if (!is_array($job) || ($job['dump'] ?? '') !== 'success' || ($job['archive'] ?? '') !== 'success') {
                    continue;
                }
                $source = $job['source'] ?? null;
                $database = $job['database'] ?? null;
                if (!is_string($source) || !is_string($database)) {
                    continue;
                }
                $key = $source . "\0" . $database;
                if (isset($found[$key])) {
                    continue;
                }
                $found[$key] = [
                    'filename' => is_string($job['filename'] ?? null) ? $job['filename'] : '',
                    'tableCount' => is_int($job['tableCount'] ?? null) ? $job['tableCount'] : null,
                    'bytes' => is_int($job['bytes'] ?? null) ? $job['bytes'] : null,
                ];
            }
        }
        return $found;
    }

    /** @return list<array{runId: string, filename: string, result: string}> */
    public function verify(?string $key = null): array
    {
        if ($key === '') {
            $key = null;
        }
        $results = [];
        foreach ($this->runDirectories() as $run) {
            if ($run['manifest'] === null) {
                $results[] = ['runId' => $run['runId'], 'filename' => 'manifest.json', 'result' => 'unreadable'];
                continue;
            }
            $expected = [];
            $jobs = is_array($run['manifest']['jobs'] ?? null) ? $run['manifest']['jobs'] : [];
            foreach ($jobs as $job) {
                if (!is_array($job) || ($job['archive'] ?? '') !== 'success') {
                    continue;
                }
                $filename = $job['filename'] ?? '';
                if (!is_string($filename) || !preg_match(self::DUMP_NAME, $filename)) {
                    $results[] = ['runId' => $run['runId'], 'filename' => 'invalid', 'result' => 'unreadable'];
                    continue;
                }
                $expected[$filename] = is_string($job['sha256'] ?? null) ? $job['sha256'] : '';
            }
            foreach ($expected as $filename => $hash) {
                $file = $run['path'] . '/' . $filename;
                clearstatcache(true, $file);
                if (is_link($file) || !is_file($file)) {
                    $results[] = ['runId' => $run['runId'], 'filename' => $filename, 'result' => 'missing'];
                    continue;
                }
                if (!preg_match('/^[a-f0-9]{64}$/D', $hash)) {
                    $results[] = ['runId' => $run['runId'], 'filename' => $filename, 'result' => 'legacy'];
                    continue;
                }
                $actual = hash_file('sha256', $file);
                if ($actual === false) {
                    $results[] = ['runId' => $run['runId'], 'filename' => $filename, 'result' => 'unreadable'];
                    continue;
                }
                if (!hash_equals($hash, $actual)) {
                    $results[] = ['runId' => $run['runId'], 'filename' => $filename, 'result' => 'mismatch'];
                    continue;
                }
                $result = 'ok';
                if ($key !== null && str_ends_with($filename, '.enc')) {
                    $result = $this->authenticateStored($run['path'], $filename, $key);
                }
                $results[] = ['runId' => $run['runId'], 'filename' => $filename, 'result' => $result];
            }
            foreach ($this->entries($run['path']) as $entry) {
                if ($entry === 'manifest.json' || isset($expected[$entry]) || !preg_match(self::DUMP_NAME, $entry)) {
                    continue;
                }
                $results[] = ['runId' => $run['runId'], 'filename' => $entry, 'result' => 'extra'];
            }
        }
        return $results;
    }

    /** Delete only complete, successful, recognized runs under sql_storage; preserve unknown contents. */
    public function prune(int $retentionDays): void
    {
        $this->pruneAt($this->basePath, $retentionDays);
    }

    /**
     * Delete expired successful runs whose date directories sit directly under $base.
     * The mirror root uses that layout. Returns how many run directories were removed.
     */
    public function pruneAt(string $base, int $retentionDays): int
    {
        if (is_link($base)) {
            throw new RuntimeException('The retention directory is not a real directory.');
        }
        $resolved = realpath($base);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('The retention directory is not a real directory.');
        }
        $removed = 0;
        $cutoff = (new DateTimeImmutable('today'))->modify('-' . $retentionDays . ' days')->format('Ymd');
        foreach ($this->entries($resolved) as $date) {
            if (!preg_match('/^[0-9]{8}$/D', $date) || $date > $cutoff) {
                continue;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Ymd', $date);
            if (!$parsed || $parsed->format('Ymd') !== $date) {
                continue;
            }
            $datePath = $resolved . '/' . $date;
            if (!$this->isDirectDirectory($datePath, $resolved)) {
                continue;
            }
            foreach ($this->entries($datePath) as $run) {
                if (!preg_match('/^[0-9]{6}-[a-f0-9]{16}$/D', $run)) {
                    continue;
                }
                $runPath = $datePath . '/' . $run;
                if (!$this->isDirectDirectory($runPath, $datePath) || $this->sameStringPath($runPath, $this->runPath ?? '')) {
                    continue;
                }
                $manifestPath = $runPath . '/manifest.json';
                if (is_link($manifestPath) || !is_file($manifestPath) || filesize($manifestPath) > 1048576) {
                    continue;
                }
                $content = file_get_contents($manifestPath);
                if ($content === false) {
                    throw new RuntimeException('Cannot read an archived manifest.');
                }
                $manifest = json_decode($content, true);
                if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1
                    || ($manifest['status'] ?? null) !== 'success'
                    || ($manifest['runId'] ?? null) !== $run
                    || empty($manifest['completedAt']) || empty($manifest['jobs']) || !is_array($manifest['jobs'])) {
                    continue;
                }
                $expected = ['manifest.json'];
                $valid = true;
                foreach ($manifest['jobs'] as $job) {
                    $filename = $job['filename'] ?? '';
                    if (!is_string($filename) || !preg_match(self::DUMP_NAME, $filename)
                        || ($job['dump'] ?? '') !== 'success' || ($job['archive'] ?? '') !== 'success'
                        || !in_array($job['restore'] ?? '', ['success', 'disabled'], true)) {
                        $valid = false;
                        break;
                    }
                    $expected[] = $filename;
                }
                $actual = $this->entries($runPath);
                sort($expected);
                sort($actual);
                if (!$valid || $expected !== $actual) {
                    continue;
                }
                foreach ($expected as $filename) {
                    $file = $runPath . '/' . $filename;
                    if (is_link($file) || !is_file($file) || !self::samePath(dirname((string) realpath($file)), $runPath)) {
                        $valid = false;
                        break;
                    }
                }
                if (!$valid) {
                    continue;
                }
                // Keep the manifest until all SQL files have been removed.
                foreach (array_diff($expected, ['manifest.json']) as $filename) {
                    if (!unlink($runPath . '/' . $filename)) {
                        throw new RuntimeException('Cannot remove an expired backup file.');
                    }
                }
                if (!unlink($manifestPath) || !rmdir($runPath)) {
                    throw new RuntimeException('Cannot remove an expired backup directory.');
                }
                $removed++;
            }
            if ($this->entries($datePath) === [] && !rmdir($datePath)) {
                throw new RuntimeException('Cannot remove an empty backup date directory.');
            }
        }
        return $removed;
    }

    /**
     * Delete expired failed runs and abandoned running runs under sql_storage.
     * Successes and unrecognized contents are kept. A missing directory removes nothing.
     */
    public function pruneFailed(int $retentionDays): int
    {
        if (is_link($this->basePath)) {
            throw new RuntimeException('The retention directory is not a real directory.');
        }
        if (!file_exists($this->basePath)) {
            return 0;
        }
        $resolved = realpath($this->basePath);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('The retention directory is not a real directory.');
        }
        $removed = 0;
        $cutoff = (new DateTimeImmutable('today'))->modify('-' . $retentionDays . ' days')->format('Ymd');
        foreach ($this->entries($resolved) as $date) {
            if (!preg_match('/^[0-9]{8}$/D', $date) || $date > $cutoff) {
                continue;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Ymd', $date);
            if (!$parsed || $parsed->format('Ymd') !== $date) {
                continue;
            }
            $datePath = $resolved . '/' . $date;
            if (!$this->isDirectDirectory($datePath, $resolved)) {
                continue;
            }
            foreach ($this->entries($datePath) as $run) {
                if (!preg_match('/^[0-9]{6}-[a-f0-9]{16}$/D', $run)) {
                    continue;
                }
                $runPath = $datePath . '/' . $run;
                if (!$this->isDirectDirectory($runPath, $datePath) || $this->sameStringPath($runPath, $this->runPath ?? '')) {
                    continue;
                }
                $files = $this->removableFailedFiles($runPath, $run);
                if ($files === null) {
                    continue;
                }
                foreach (array_diff($files, ['manifest.json']) as $filename) {
                    if (!unlink($runPath . '/' . $filename)) {
                        throw new RuntimeException('Cannot remove an expired backup file.');
                    }
                }
                if (!unlink($runPath . '/manifest.json') || !rmdir($runPath)) {
                    throw new RuntimeException('Cannot remove an expired backup directory.');
                }
                $removed++;
            }
            if ($this->entries($datePath) === [] && !rmdir($datePath)) {
                throw new RuntimeException('Cannot remove an empty backup date directory.');
            }
        }
        return $removed;
    }

    /** @return list<string>|null Filenames that may be deleted, or null when the run must be kept. */
    private function removableFailedFiles(string $runPath, string $run): ?array
    {
        $manifestPath = $runPath . '/manifest.json';
        if (is_link($manifestPath) || !is_file($manifestPath) || filesize($manifestPath) > 1048576) {
            return null;
        }
        $content = file_get_contents($manifestPath);
        if ($content === false) {
            throw new RuntimeException('Cannot read an archived manifest.');
        }
        $manifest = json_decode($content, true);
        if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1
            || ($manifest['runId'] ?? null) !== $run
            || !in_array($manifest['status'] ?? null, ['failed', 'running'], true)
            || !is_array($manifest['jobs'] ?? null)) {
            return null;
        }
        foreach ($manifest['jobs'] as $job) {
            $filename = is_array($job) ? ($job['filename'] ?? null) : null;
            if (!is_string($filename) || !preg_match(self::DUMP_NAME, $filename)) {
                return null;
            }
        }
        $files = $this->entries($runPath);
        foreach ($files as $filename) {
            if (!preg_match(self::FAILED_RESIDUE, $filename)) {
                return null;
            }
            $file = $runPath . '/' . $filename;
            if (is_link($file) || !is_file($file) || !self::samePath(dirname((string) realpath($file)), $runPath)) {
                return null;
            }
        }
        return $files;
    }

    public static function ensureDirectory(string $path, string $parent): void
    {
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new RuntimeException('Storage path must be a real directory.');
        }
        if (!is_dir($path) && !mkdir($path, 0700)) {
            throw new RuntimeException('Cannot create a storage directory.');
        }
        if (!self::samePath(dirname((string) realpath($path)), $parent)) {
            throw new RuntimeException('Storage directory resolves outside its expected parent.');
        }
    }

    private function plainName(string $filename): string
    {
        $name = $filename;
        if (str_ends_with($name, '.enc')) {
            $name = substr($name, 0, -4);
        }
        if (str_ends_with($name, '.gz')) {
            $name = substr($name, 0, -3);
        }
        if (!str_ends_with($name, '.sql')) {
            throw new RuntimeException('Invalid backup filename or uninitialized storage.');
        }
        return $name;
    }

    private function occupiedFile(string $path): bool
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Refusing a linked dump file.');
        }
        return is_file($path) && filesize($path) > 0;
    }

    private function discardPlainPartial(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new RuntimeException('Refusing a linked dump file.');
        }
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException('Cannot remove the uncompressed dump after compression.');
        }
    }

    private function discardFile(string $path): void
    {
        if (!is_link($path) && is_file($path)) {
            @unlink($path);
        }
    }

    private function inflateGzip(string $source): string
    {
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('Reading a compressed dump requires the PHP zlib extension.');
        }
        $temporary = $this->runPath . '/.restore-' . bin2hex(random_bytes(8)) . '.sql';
        $input = gzopen($source, 'rb');
        $output = @fopen($temporary, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                gzclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            $this->discardFile($temporary);
            throw new RuntimeException('Cannot decompress the archived dump.');
        }
        $bytes = 0;
        try {
            while (!gzeof($input)) {
                $chunk = gzread($input, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('Cannot decompress the archived dump.');
                }
                if ($chunk === '') {
                    break;
                }
                if (fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Cannot write the decompressed dump.');
                }
                $bytes += strlen($chunk);
            }
            if (!gzclose($input)) {
                $input = null;
                throw new RuntimeException('The compressed dump failed integrity validation.');
            }
            $input = null;
            if (!fflush($output)) {
                throw new RuntimeException('Cannot write the decompressed dump.');
            }
        } catch (Throwable $error) {
            if (is_resource($input)) {
                gzclose($input);
            }
            fclose($output);
            $this->discardFile($temporary);
            throw $error;
        }
        fclose($output);
        if ($bytes === 0) {
            $this->discardFile($temporary);
            throw new RuntimeException('The compressed dump is empty.');
        }
        return $temporary;
    }

    private function moveIntoPlace(string $partial, string $destination): void
    {
        if (file_exists($destination) || is_link($destination) || is_link($partial) || !is_file($partial) || !rename($partial, $destination)) {
            throw new RuntimeException('Cannot publish the dump; the partial file has been preserved.');
        }
    }

    private function writeGzip(string $source, string $destination): void
    {
        if (is_link($destination) || file_exists($destination)) {
            throw new RuntimeException('Refusing to overwrite a compressed dump.');
        }
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('Compression requires the PHP zlib extension.');
        }
        $input = fopen($source, 'rb');
        $output = gzopen($destination, 'wb6');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                gzclose($output);
            }
            throw new RuntimeException('Cannot compress the dump.');
        }
        try {
            while (!feof($input)) {
                $chunk = fread($input, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('Cannot read the dump for compression.');
                }
                if ($chunk === '') {
                    break;
                }
                if (gzwrite($output, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Cannot write the compressed dump.');
                }
            }
        } catch (Throwable $error) {
            fclose($input);
            gzclose($output);
            @unlink($destination);
            throw $error;
        }
        fclose($input);
        if (!gzclose($output)) {
            @unlink($destination);
            throw new RuntimeException('Cannot finish the compressed dump.');
        }
    }

    /** Authenticate ciphertext in the run directory and remove every temporary file. */
    private function authenticateStored(string $runPath, string $filename, string $key): string
    {
        $archived = $runPath . '/' . $filename;
        $gzip = str_contains($filename, '.sql.gz');
        $temporary = $runPath . '/.verify-' . bin2hex(random_bytes(8)) . ($gzip ? '.sql.gz' : '.sql');
        try {
            ArchiveCrypto::decryptFile($archived, $temporary, $key);
            if ($gzip) {
                $this->assertGzipIntact($temporary);
            } else {
                clearstatcache(true, $temporary);
                if (is_link($temporary) || !is_file($temporary) || filesize($temporary) === 0) {
                    return 'unreadable';
                }
            }
            return 'ok';
        } catch (Throwable $error) {
            return str_contains($error->getMessage(), 'authentication') ? 'auth' : 'unreadable';
        } finally {
            $this->discardFile($temporary);
        }
    }

    private function assertGzipIntact(string $path): void
    {
        $input = gzopen($path, 'rb');
        if ($input === false) {
            throw new RuntimeException('Cannot read the compressed dump.');
        }
        $bytes = 0;
        while (!gzeof($input)) {
            $chunk = gzread($input, 1048576);
            if ($chunk === false) {
                gzclose($input);
                throw new RuntimeException('The compressed dump is unreadable.');
            }
            if ($chunk === '') {
                break;
            }
            $bytes += strlen($chunk);
        }
        if (!gzclose($input) || $bytes === 0) {
            throw new RuntimeException('The compressed dump failed integrity validation.');
        }
    }

    private function writeManifestAt(string $directory, array $manifest): void
    {
        $temporary = $directory . '/manifest.json.tmp';
        $destination = $directory . '/manifest.json';
        if (is_link($temporary) || is_link($destination) || is_link($directory)) {
            throw new RuntimeException('Refusing a linked backup manifest.');
        }
        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
        $written = file_put_contents($temporary, $json, LOCK_EX) === strlen($json);
        if (!$written || !rename($temporary, $destination)) {
            if (!is_link($temporary) && is_file($temporary)) {
                @unlink($temporary);
            }
            throw new RuntimeException('Cannot persist the backup manifest.');
        }
    }

    private function createMirrorDestination(string $mirrorRoot): string
    {
        $resolvedRoot = realpath($mirrorRoot);
        if ($this->runPath === null || $resolvedRoot === false || !is_dir($resolvedRoot) || is_link($mirrorRoot)) {
            throw new RuntimeException('The mirror directory is not available.');
        }
        $runId = basename($this->runPath);
        $date = basename(dirname($this->runPath));
        if (!preg_match('/^[0-9]{8}$/D', $date) || !preg_match('/^[0-9]{6}-[a-f0-9]{16}$/D', $runId)) {
            throw new RuntimeException('Refusing to mirror an unrecognized backup directory.');
        }
        $datePath = $resolvedRoot . '/' . $date;
        $destination = $datePath . '/' . $runId;
        if (is_link($datePath) || (file_exists($datePath) && !is_dir($datePath)) || is_link($destination) || file_exists($destination)) {
            throw new RuntimeException('The mirror destination already exists or is not a real directory.');
        }
        $createdDate = false;
        if (!is_dir($datePath)) {
            if (!mkdir($datePath, 0700)) {
                throw new RuntimeException('Cannot create the mirror date directory.');
            }
            $createdDate = true;
        }
        if (!$this->isDirectDirectory($datePath, $resolvedRoot) || !mkdir($destination, 0700) || !$this->isDirectDirectory($destination, $datePath)) {
            if (is_dir($destination) && !is_link($destination)) {
                @rmdir($destination);
            }
            if ($createdDate && is_dir($datePath)) {
                @rmdir($datePath);
            }
            throw new RuntimeException('The mirror destination resolves outside the mirror directory.');
        }
        return $destination;
    }

    private function mirrorDestination(string $mirrorRoot): string
    {
        $resolvedRoot = realpath($mirrorRoot);
        if ($this->runPath === null || $resolvedRoot === false) {
            throw new RuntimeException('The mirror directory is not available.');
        }
        $destination = $resolvedRoot . '/' . basename(dirname($this->runPath)) . '/' . basename($this->runPath);
        if (!$this->isDirectDirectory($destination, dirname($destination))) {
            throw new RuntimeException('The mirrored backup directory is not available.');
        }
        return $destination;
    }

    private function copyVerified(string $source, string $destination, string $expectedHash): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $expectedHash)) {
            throw new RuntimeException('Cannot mirror a dump without a SHA-256 checksum.');
        }
        clearstatcache(true, $source);
        if (is_link($source) || !is_file($source)) {
            throw new RuntimeException('Cannot mirror a missing dump.');
        }
        $actual = hash_file('sha256', $source);
        if ($actual === false || !hash_equals($expectedHash, $actual)) {
            throw new RuntimeException('Refusing to mirror a dump whose checksum does not match the manifest.');
        }
        $partial = $destination . '.partial';
        if (is_link($destination) || file_exists($destination) || is_link($partial) || file_exists($partial)) {
            throw new RuntimeException('The mirror file already exists.');
        }
        if (!copy($source, $partial)) {
            throw new RuntimeException('Cannot copy a dump to the mirror.');
        }
        $copied = hash_file('sha256', $partial);
        if ($copied === false || !hash_equals($expectedHash, $copied) || !rename($partial, $destination)) {
            if (is_file($partial)) {
                @unlink($partial);
            }
            throw new RuntimeException('The mirrored dump failed checksum verification.');
        }
    }

    private function removeOwnedDirectory(string $path, string $parent): void
    {
        if (is_link($path) || !is_dir($path) || !$this->isDirectDirectory($path, $parent)) {
            return;
        }
        foreach ($this->entries($path) as $entry) {
            $file = $path . '/' . $entry;
            if (!is_link($file) && is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($path);
    }

    /** @return list<array{date: string, runId: string, path: string, manifest: ?array, error: ?string}> */
    private function runDirectories(): array
    {
        if (is_link($this->basePath) || !is_dir($this->basePath)) {
            return [];
        }
        $runs = [];
        foreach ($this->entries($this->basePath) as $date) {
            if (!preg_match('/^[0-9]{8}$/D', $date)) {
                continue;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Ymd', $date);
            if (!$parsed || $parsed->format('Ymd') !== $date) {
                continue;
            }
            $datePath = $this->basePath . '/' . $date;
            if (!$this->isDirectDirectory($datePath, $this->basePath)) {
                continue;
            }
            foreach ($this->entries($datePath) as $run) {
                if (!preg_match('/^[0-9]{6}-[a-f0-9]{16}$/D', $run)) {
                    continue;
                }
                $runPath = $datePath . '/' . $run;
                if (!$this->isDirectDirectory($runPath, $datePath)) {
                    continue;
                }
                $manifest = null;
                $error = null;
                $manifestPath = $runPath . '/manifest.json';
                if (is_link($manifestPath) || !is_file($manifestPath)) {
                    $error = 'Manifest is missing.';
                } elseif (filesize($manifestPath) > 1048576) {
                    $error = 'Manifest is too large.';
                } else {
                    $content = file_get_contents($manifestPath);
                    $decoded = $content === false ? null : json_decode($content, true);
                    if (!is_array($decoded)) {
                        $error = 'Manifest is unreadable.';
                    } else {
                        $manifest = $decoded;
                    }
                }
                $runs[] = ['date' => $date, 'runId' => $run, 'path' => $runPath, 'manifest' => $manifest, 'error' => $error];
            }
        }
        return $runs;
    }

    private function isDirectDirectory(string $path, string $parent): bool
    {
        return !is_link($path) && is_dir($path) && self::samePath(dirname((string) realpath($path)), $parent);
    }

    private function sameStringPath(string $left, string $right): bool
    {
        $left = str_replace('\\', '/', $left);
        $right = str_replace('\\', '/', $right);
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    private static function samePath(string $left, string $right): bool
    {
        $left = str_replace('\\', '/', $left);
        $right = str_replace('\\', '/', (string) realpath($right));
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    private function entries(string $path): array
    {
        $entries = scandir($path);
        if ($entries === false) {
            throw new RuntimeException('Cannot enumerate a backup directory.');
        }
        return array_values(array_diff($entries, ['.', '..']));
    }
}
