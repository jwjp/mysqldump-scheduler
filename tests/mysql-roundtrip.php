<?php

declare(strict_types=1);

/**
 * Optional proof against two MySQL 8 containers. Not part of tests/run.php.
 * Exits 0 when Docker or the host client is missing, and 1 when the round trip fails.
 */

date_default_timezone_set('Asia/Seoul');

$php = PHP_BINARY;
$project = dirname(__DIR__);
$docker = findTool(['docker', 'docker.exe']);
$mysql = findTool([
    'C:\\Program Files\\MySQL\\MySQL Server 8.0\\bin\\mysql.exe',
    'C:\\Program Files\\MySQL\\MySQL Server 8.4\\bin\\mysql.exe',
    'mysql',
    'mysql.exe',
]);
$mysqldump = findTool([
    'C:\\Program Files\\MySQL\\MySQL Server 8.0\\bin\\mysqldump.exe',
    'C:\\Program Files\\MySQL\\MySQL Server 8.4\\bin\\mysqldump.exe',
    'mysqldump',
    'mysqldump.exe',
]);

if ($docker === null || $mysql === null || $mysqldump === null) {
    echo "Skipping MySQL round trip: Docker or the host mysql client is missing.\n";
    exit(0);
}
if (command([$docker, 'info'], 20)['exitCode'] !== 0) {
    echo "Skipping MySQL round trip: Docker is not available.\n";
    exit(0);
}

$suffix = bin2hex(random_bytes(3));
$sourceName = 'mds-rt-' . $suffix . '-source';
$targetName = 'mds-rt-' . $suffix . '-target';
$config = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'mysqldump-scheduler-roundtrip-' . $suffix;
$defaults = $config . DIRECTORY_SEPARATOR . 'client.cnf';
$password = 'roundtrip-' . $suffix;
$containers = [$sourceName, $targetName];

try {
    if (!mkdir($config, 0700)) {
        throw new RuntimeException('Cannot create the round-trip configuration directory.');
    }
    file_put_contents($defaults, "[client]\nuser=root\npassword=" . $password . "\nhost=127.0.0.1\nprotocol=TCP\n");
    startServer($docker, $sourceName, 13306, 1, $password);
    startServer($docker, $targetName, 13307, 2, $password);
    waitForServer($mysql, $defaults, 13306);
    waitForServer($mysql, $defaults, 13307);

    $setup = command([
        $mysql, '--defaults-extra-file=' . $defaults, '-P', '13306', '--batch', '-e',
        "CREATE DATABASE app; CREATE TABLE app.t (id INT PRIMARY KEY, note VARCHAR(32)); INSERT INTO app.t VALUES (1, 'roundtrip');",
    ], 30);
    expect($setup, 'Create the source table');

    $settings = "slack-url = \"\"\nrestore-enabled = true\nrestore-drill = true\npreflight = true\n"
        . "localhost-host = 127.0.0.1\nlocalhost-port = 13307\nlocalhost-username = root\n"
        . 'localhost-password = "' . $password . "\"\nrestore-databases[] = app\n"
        . 'mysql-binary = "' . str_replace('\\', '/', $mysql) . "\"\n"
        . 'mysqldump-binary = "' . str_replace('\\', '/', $mysqldump) . "\"\n";
    file_put_contents($config . '/settings.ini', $settings);
    file_put_contents($config . '/database.ini', "[source]\nhost = 127.0.0.1\nport = 13306\nusername = root\npassword = \"" . $password . "\"\ndatabase[] = app\n");

    $backup = command([$php, $project . '/MySQLDump.php', '--config-dir=' . $config], 600);
    expect($backup, 'Backup, drill, and restore');
    $manifests = glob($config . '/sql_storage/*/*/manifest.json');
    if (!is_array($manifests) || count($manifests) !== 1) {
        throw new RuntimeException('Expected one backup manifest.');
    }
    $manifest = json_decode((string) file_get_contents($manifests[0]), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['status'] ?? '') !== 'success' || ($manifest['jobs'][0]['drill'] ?? '') !== 'success' || ($manifest['jobs'][0]['restore'] ?? '') !== 'success') {
        throw new RuntimeException('The round trip did not record a successful dump, drill, and restore.');
    }
    $point = $manifest['sources']['source'] ?? null;
    if (!is_array($point) || !is_string($point['serverUuid'] ?? null) || ($point['logBin'] ?? null) !== true
        || !is_string($point['binlogFile'] ?? null) || !is_string($point['gtidExecuted'] ?? null) || $point['gtidExecuted'] === '') {
        throw new RuntimeException('The manifest is missing the source server_uuid or binary log fields.');
    }
    $sqlFiles = glob($config . '/sql_storage/*/*/*.sql');
    if (!is_array($sqlFiles) || count($sqlFiles) !== 1) {
        throw new RuntimeException('Expected one plain SQL archive.');
    }
    $sql = (string) file_get_contents($sqlFiles[0]);
    foreach (['-- Current Database: `app`', 'DROP DATABASE IF EXISTS `app`', 'CREATE DATABASE', 'USE `app`'] as $header) {
        if (!str_contains($sql, $header)) {
            throw new RuntimeException('The archived dump is missing a mysqldump header: ' . $header);
        }
    }
    if (str_contains($sql, 'app__drill')) {
        throw new RuntimeException('The archived dump was rewritten for the scratch database.');
    }
    expectQuery($mysql, $defaults, 13307, "SELECT note FROM app.t", "roundtrip\n", 'Restored row');
    expectQuery($mysql, $defaults, 13307, "SELECT SCHEMA_NAME FROM information_schema.schemata WHERE schema_name = 'app__drill'", '', 'Scratch database removed');

    $deleted = command([$mysql, '--defaults-extra-file=' . $defaults, '-P', '13307', '--batch', '-e', 'DELETE FROM app.t'], 30);
    expect($deleted, 'Delete the restored row');
    $again = command([$php, $project . '/MySQLDump.php', '--config-dir=' . $config, '--restore-run=' . $manifest['runId']], 600);
    expect($again, 'Restore the archived run');
    expectQuery($mysql, $defaults, 13307, "SELECT note FROM app.t", "roundtrip\n", 'Row after --restore-run');
    echo "MySQL round trip passed for run " . $manifest['runId'] . ".\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    foreach ($containers as $name) {
        command([$docker, 'rm', '-f', $name], 60);
    }
    removeTree($config);
}

function startServer(string $docker, string $name, int $port, int $serverId, string $password): void
{
    $result = command([
        $docker, 'run', '-d', '--name', $name,
        '-p', '127.0.0.1:' . $port . ':3306',
        '-e', 'MYSQL_ROOT_PASSWORD=' . $password,
        '-e', 'MYSQL_ROOT_HOST=%',
        'mysql:8.0',
        '--log-bin=binlog', '--server-id=' . $serverId,
        '--gtid-mode=ON', '--enforce-gtid-consistency=ON',
    ], 600);
    expect($result, 'Start ' . $name);
}

function waitForServer(string $mysql, string $defaults, int $port): void
{
    $last = '';
    for ($attempt = 0; $attempt < 90; $attempt++) {
        $result = command([$mysql, '--defaults-extra-file=' . $defaults, '-P', (string) $port, '--batch', '-e', 'SELECT 1'], 10);
        if ($result['exitCode'] === 0) {
            return;
        }
        $last = trim($result['stderr']);
        sleep(2);
    }
    throw new RuntimeException('MySQL on port ' . $port . ' did not become ready. ' . $last);
}

function expectQuery(string $mysql, string $defaults, int $port, string $sql, string $expected, string $label): void
{
    $result = command([$mysql, '--defaults-extra-file=' . $defaults, '-P', (string) $port, '--batch', '--skip-column-names', '-e', $sql], 30);
    expect($result, $label);
    if (trim($result['stdout']) !== trim($expected)) {
        throw new RuntimeException($label . ' returned ' . json_encode(trim($result['stdout'])) . '.');
    }
}

function expect(array $result, string $label): void
{
    if ($result['exitCode'] !== 0) {
        $detail = trim($result['stderr'] . "\n" . $result['stdout']);
        throw new RuntimeException($label . ' failed (exit ' . $result['exitCode'] . '). ' . $detail);
    }
}

function findTool(array $candidates): ?string
{
    $found = [];
    foreach ($candidates as $candidate) {
        if (strpbrk($candidate, '/\\') !== false) {
            if (is_file($candidate)) {
                $found[] = $candidate;
            }
            continue;
        }
        $found = array_merge($found, whichAll($candidate));
    }
    foreach ($found as $path) {
        if (str_ends_with(strtolower($path), '.exe')) {
            return $path;
        }
    }
    return $found[0] ?? null;
}

/** @return list<string> */
function whichAll(string $name): array
{
    $finder = PHP_OS_FAMILY === 'Windows' ? 'where.exe' : 'command';
    $arguments = PHP_OS_FAMILY === 'Windows' ? [$finder, $name] : [$finder, '-v', $name];
    $result = command($arguments, 10);
    if ($result['exitCode'] !== 0) {
        return [];
    }
    $found = [];
    foreach (preg_split("/\r\n|\n|\r/", trim($result['stdout'])) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && is_file($line)) {
            $found[] = $line;
        }
    }
    return $found;
}

/** @return array{exitCode: int, stdout: string, stderr: string} */
function command(array $arguments, int $timeout): array
{
    $stdout = tempnam(sys_get_temp_dir(), 'mds-out-');
    $stderr = tempnam(sys_get_temp_dir(), 'mds-err-');
    if ($stdout === false || $stderr === false) {
        throw new RuntimeException('Cannot create process output files.');
    }
    $process = proc_open($arguments, [
        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'rb'],
        1 => ['file', $stdout, 'wb'],
        2 => ['file', $stderr, 'wb'],
    ], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        @unlink($stdout);
        @unlink($stderr);
        throw new RuntimeException('Cannot start a process.');
    }
    $deadline = time() + $timeout;
    $exitCode = null;
    while (true) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exitCode = $status['exitcode'];
            break;
        }
        if (time() > $deadline) {
            proc_terminate($process);
            proc_close($process);
            $output = (string) file_get_contents($stdout);
            $errors = (string) file_get_contents($stderr);
            @unlink($stdout);
            @unlink($stderr);
            return ['exitCode' => 124, 'stdout' => $output, 'stderr' => $errors . "\nTimed out."];
        }
        usleep(200000);
    }
    proc_close($process);
    $output = (string) file_get_contents($stdout);
    $errors = (string) file_get_contents($stderr);
    @unlink($stdout);
    @unlink($stderr);
    return ['exitCode' => (int) $exitCode, 'stdout' => $output, 'stderr' => $errors];
}

function removeTree(string $path): void
{
    if ($path === '' || !file_exists($path)) {
        return;
    }
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
        removeTree($path . DIRECTORY_SEPARATOR . $entry);
    }
    @rmdir($path);
}
