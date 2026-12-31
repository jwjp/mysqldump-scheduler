# MySQL Backup Scheduler

A PHP CLI tool for Windows Task Scheduler, WSL, and Linux. It backs up databases from multiple MySQL servers to SQL files and can optionally restore them to a dedicated local MySQL server. Each archived dump gets a SHA-256 checksum. Execution results and errors are recorded in files, with optional Slack notifications. Dumps can be gzip-compressed or encrypted, and a successful run can be copied to a second directory.

**The default behavior is to create SQL backups only.** Local restoration requires both `restore-enabled = true` and an explicit list of databases allowed for restoration. When enabled, restoration deletes each target database with `DROP DATABASE` and recreates it.

## Installation

1. Install **PHP 8.3 or later CLI** on Windows and add `php.exe` to PATH. Composer is not required. Slack notifications require the PHP cURL extension and a trusted CA certificate configuration.
2. Install MySQL 8.0 or later clients (`mysql.exe` and `mysqldump.exe`) compatible with the remote server version. Add them to PATH or specify their absolute paths in `settings.ini`. A local MySQL server is not required when creating SQL backups only. This tool targets MySQL; compatibility with MariaDB client options and server identification is not guaranteed.
3. Copy the example configuration files, then edit the connection details and backup targets.

```powershell
Copy-Item .\database.ini.example .\database.ini
Copy-Item .\settings.ini.example .\settings.ini
```

4. Validate the configuration.

```powershell
php.exe .\MySQLDump.php --check
```

`--check` validates configuration only. It does not connect to databases, send Slack requests, or create directories, logs, or backup files. Use `--probe` to test connectivity and, when restoration or a scratch drill is enabled, server identity. A backup also runs a metadata-only preflight (`preflight`, default on) before each full dump. Account permissions and a restorable dump still have to be verified with a real backup or `--drill`.

## Usage

```powershell
# Default configuration directory: the directory containing MySQLDump.php
php.exe .\MySQLDump.php

# Separate configuration directory: use an absolute path for scheduled runs
php.exe .\MySQLDump.php --config-dir="D:\MySQL Backups"

# Validate configuration only
php.exe .\MySQLDump.php --config-dir="D:\MySQL Backups" --check

# Connect, and compare server identities when restore is enabled, without dumping
php.exe .\MySQLDump.php --probe

# Show recorded runs, or recompute checksums. Neither command takes the lock.
php.exe .\MySQLDump.php --list
php.exe .\MySQLDump.php --verify

# Exit 5 when the newest backup failed, or the newest success is missing or older than health-max-age-hours.
# A run still marked running is left alone. When slack-url is set, a failure is also sent to Slack.
php.exe .\MySQLDump.php --health

# Delete expired successful copies in the configured mirror. This does not run during a backup.
php.exe .\MySQLDump.php --prune-mirror

# Delete expired failed backups and partial files. Successes are kept. This does not run during a backup.
php.exe .\MySQLDump.php --prune-failed

# Import the newest successful backup into scratch databases, then drop those databases.
php.exe .\MySQLDump.php --drill

# Import one archived run onto the restore allowlist. This drops those databases.
php.exe .\MySQLDump.php --restore-run=153045-0123456789abcdef

# Back up one source, or one database on that source
php.exe .\MySQLDump.php --only=source01
php.exe .\MySQLDump.php --only=source01/app

# Show help
php.exe .\MySQLDump.php --help
```

The configuration directory must contain `database.ini` and `settings.ini`. Backups, execution records, and the lock file are also stored beneath this directory. The default configuration directory is based on the script location, so the PHP source does not need path changes for Task Scheduler. A relative path supplied through `--config-dir` is resolved against the current working directory.

| Exit code | Meaning |
| --- | --- |
| `0` | Complete success, including notifications. Also a clean checksum report, a run listing, a fresh `--health` result, a mirror prune, a failed-run prune, or successful help output or configuration validation |
| `1` | Configuration, backup, restoration, drill, anomaly, file storage or cleanup, logging, probe, mirror prune, failed-run prune, or checksum verification error |
| `2` | Invalid CLI arguments |
| `3` | Another backup, probe, drill, archived restore, mirror prune, or failed-run prune is already using the same configuration directory |
| `4` | Dumps, restores, drill, mirror, and retention succeeded, but a Slack notification failed. The manifest status stays `success` |
| `5` | `--health` found a failed or unusable newest backup, no successful backup, an unreadable completion time, or a backup older than `health-max-age-hours`. A run still marked running does not fail the check by itself. The code stays `5` when the Slack notice fails |

`--list` only reads `sql_storage`. It does not load configuration, send notifications, or take the lock. `--verify` always recomputes checksums from `sql_storage`, including when `settings.ini` or `database.ini` cannot be loaded, and then prints that encryption was not checked. When configuration loads and `encrypt` is true, a matching checksum is followed by authentication of each `.enc` file. A `.sql.gz.enc` file must also inflate to a non-empty dump. A wrong key is reported as `auth`. A checksum mismatch is not decrypted. `--list` exits `0` even when older runs failed; it is a report. `--verify` exits `1` when an archived file is missing, unreadable, unexpected, different from its SHA-256, or fails authentication. Archives created before checksums existed are reported as legacy and do not by themselves fail the command.

`--health` loads `settings.ini` so it can read `health-max-age-hours` (default 26, range 1–8760). It does not take the lock, connect to MySQL, or create a log. Exit `5` also happens when the newest run failed or is unusable, even if an older success is inside `health-max-age-hours`. A run still marked `running` is left alone, so a backup in progress does not page. When the newest attempt is `success` or `running`, exit `0` means the newest manifest with status `success` and a completion time is within the limit. Exit `5` also means there is no such backup, its completion time cannot be read, or it is older than the limit. If nothing has succeeded, including when the newest run is still `running`, the message stays that no successful backup is recorded. A run whose data succeeded and whose only problem was notification (exit `4`) still counts as success. When the check fails and `slack-url` is set, that message is sent to Slack. A fresh success does not send it. If Slack cannot be reached, the failure is written to stderr and the exit code remains `5`.

`--probe` opens a connection to each selected source and runs `SELECT @@version`. When restoration or a scratch drill is enabled it also connects to the local target and refuses the same `server_uuid` used by a backup. It does not dump data, and a successful probe does not prove that the account can read every table, view, routine, or event. Probe writes `logs/scheduler.log` and takes the same lock as a backup. `--only` limits `--check`, `--probe`, `--drill`, `--restore-run`, and a backup to one source or to `source/database`. It does not change `--list`, `--verify`, `--health`, `--prune-mirror`, or `--prune-failed`.

`--drill` and `--restore-run` take the lock and write a log. They do not create a new dump, mirror the run, or prune old runs. `--drill` imports the newest successful run into `{database}__drill` on the loopback server, compares base-table counts when both sides can be counted, and always drops that scratch database. `--restore-run` imports one run id onto the real allowlist, which drops those databases. Both require a checksum match and refuse a run that still contains a `.partial` file. If the source server answers, its `server_uuid` must differ from the target. If the source is down, the `server_uuid` recorded in that run's manifest is used instead; a missing value refuses the restore. Use the same `--only` selector the backup used when the run does not contain every database in the current configuration.

## Remote database configuration

Each section in `database.ini` represents a source server. See [database.ini.example](database.ini.example) for the configuration format.

```ini
[source01]
host = "db-host.internal"
port = 3306
username = "backup_reader"
password = "replace-with-your-password"
database[0] = "app"
database[1] = "analytics"
ignore-table[1] = "temporary_report,import_staging"
```

- Section names must be 1–64 characters long and begin with an ASCII letter or digit. Subsequent characters may also include `_` and `-`. Source names that differ only in case are treated as duplicates.
- Set `host`, `username`, `password`, and the `database[index]` entries to back up. The default `port` is `3306`.
- Database and table names must contain only ASCII letters, digits, `_`, `$`, and `-`, with a maximum length of 64 characters. The first character must be a letter, digit, or `_`.
- `ignore-table[index]` is an optional comma-separated list of tables to exclude from the database with the same index. Both the structure and data of excluded tables are omitted.
- Configuration is read using `INI_SCANNER_RAW`. Do not apply the shell escaping used by the previous implementation, such as replacing `^` with `^^`. Outer double quotes are removed, but backslashes within values are preserved, so do not add escapes such as `\\` or `\"`. For example, if the actual password is `a"b\c^&`, write `password = "a"b\c^&"`. Single quotes are treated as part of the value in this mode.
- Write each configuration value on one line. Passwords containing line breaks are not supported by this INI format.

Use a dedicated backup account with access only to the databases it needs. The permissions required to read tables, views, triggers, events, and stored routines depend on the MySQL version and server configuration. Avoid using a shared `root/root` account, and consult the [mysqldump documentation for your MySQL version](https://dev.mysql.com/doc/refman/8.4/en/mysqldump.html).

## Execution and notification settings

See [settings.ini.example](settings.ini.example) for a complete example.

| Key | Default or purpose |
| --- | --- |
| `mysql-binary` | `mysql.exe`; executable name on PATH or path to the executable |
| `mysqldump-binary` | `mysqldump.exe`; executable name on PATH or path to the executable |
| `restore-enabled` | `false`; enables local restoration |
| `localhost-host` | `127.0.0.1`; only local loopback addresses are allowed |
| `localhost-port` | `3306` |
| `localhost-username` | Dedicated restoration account; required when restoration is enabled |
| `localhost-password` | Restoration account password; required when restoration is enabled |
| `restore-databases[]` | Explicit list of databases allowed for restoration; required when restoration is enabled |
| `retention-days` | `30`; retention period for successful executions, in days |
| `process-timeout` | `3600`; timeout for an external process, in seconds |
| `compress` | `false`; stream the dump through gzip. Restore inflates it automatically |
| `preflight` | `true`; metadata-only mysqldump before each full dump. Failure skips that database |
| `encrypt` | `false`; AES-256-GCM for the stored file. Requires `encrypt-key-file` and the PHP openssl extension |
| `encrypt-key-file` | Path to 32 raw key bytes, or 64 hex characters. Never commit this file |
| `restore-drill` | `false`; during a backup, import into `{database}__drill`, compare counts, then drop the scratch database |
| `health-max-age-hours` | `26`; `--health` fails when the newest attempt failed or the newest success is older than this. A run still marked running is left alone |
| `anomaly-check` | `off`; `warn` or `fail` compares the new dump with the previous success. `fail` skips restore and drill |
| `anomaly-min-percent` | `50`; a count or stored size below this percent of the previous value is a drop. Range 1–100 |
| `mirror-directory` | Empty; copy a fully successful run into this existing directory, which must be outside the configuration directory |
| `min-free-megabytes` | `0`; refuse to start when the configuration volume has less free space. This does not predict the dump size |
| `log-max-bytes` | `10485760`; rotate `logs/scheduler.log` after this many bytes |
| `log-keep` | `5`; number of rotated logs to keep |
| `ssl-mode` | `REQUIRED`; encryption for non-loopback sources: `REQUIRED`, `PREFERRED`, `DISABLED`, `VERIFY_CA`, or `VERIFY_IDENTITY`. `REQUIRED` encrypts the connection and does not verify the server certificate. `VERIFY_CA` checks that certificate against `ssl-ca`. `VERIFY_IDENTITY` also checks the hostname. Loopback sources keep the client default |
| `ssl-ca` | Empty. PEM file required by `VERIFY_CA` and `VERIFY_IDENTITY`. When set, a non-loopback connection also receives it for `REQUIRED`, `PREFERRED`, and `DISABLED` |
| `slack-url` | Optional; Slack notifications are disabled when omitted |
| `slack-timeout` | `10`; timeout for each Slack request, in seconds |
| `slack-ca-bundle` | Optional path to a trusted CA certificate bundle |

Enclose executable paths containing spaces in double quotes in the INI file. Specify the executable only; do not append command options. Relative executable paths containing a directory separator and relative CA file paths are resolved against the configuration directory.

```ini
mysql-binary = "C:\Program Files\MySQL\MySQL Server 8.4\bin\mysql.exe"
mysqldump-binary = "C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqldump.exe"
```

Only HTTPS Slack webhook URLs under `hooks.slack.com/services/...` or `hooks.slack-gov.com/services/...` are accepted. TLS certificates are verified. If needed, set `slack-ca-bundle` to the absolute path of a CA bundle file. Backup work continues if a notification fails. When the dumps, restores, drill, mirror, and retention all succeeded, the process exits `4` and the manifest stays `status = success` with `notifications = failed`. Exit `1` is reserved for a data or storage failure. Task Scheduler shows the raw exit code, so a task that treats every non-zero result as a failed backup will still flag exit `4`. Use that code when a notification problem should be visible and distinct from lost data. Retention and `--health` treat the run as successful.

## Local restoration

Prepare a dedicated local MySQL server and restoration account, then configure them as follows:

```ini
restore-enabled = true
localhost-host = "127.0.0.1"
localhost-port = 3306
localhost-username = "backup_restore"
localhost-password = "replace-with-your-password"
restore-databases[] = "app"
restore-databases[] = "analytics"
```

When restoration is enabled, **every** database in the remote backup configuration must appear in the allowed list with exactly the same spelling and case. Database names must be unique across all jobs, including jobs from different sources; names that differ only in case are also treated as duplicates. Target databases retain their source names. The allowed list does not map or rename databases. The system databases `mysql`, `sys`, `information_schema`, and `performance_schema` cannot be restored.

Before starting the backup, the tool compares the remote and local servers' `server_uuid` values and rejects restoration to the same server. Local connection addresses are restricted to loopback addresses. Configure the restoration server and account separately from production databases even with these checks in place.

**Restoration deletes the entire existing database and recreates it.** Tables excluded by `ignore-table` are also deleted if they exist in the local database, and they are not recreated because they are absent from the dump. Existing local changes are not preserved. If restoration fails, some SQL statements may already have been applied; there is no automatic rollback. Grant deletion, creation, and restoration permissions only for the databases in the allowed list.

## Backup files and retention

```text
configuration-directory/
├─ database.ini
├─ settings.ini
├─ .mysqldump.lock
├─ logs/
│  └─ scheduler.log
└─ sql_storage/
   └─ YYYYMMDD/
      └─ <timestamp-random-run-id>/
         ├─ dump-001-source01-app.sql
         └─ manifest.json
```

With `compress = true`, the archived name is `dump-001-source01-app.sql.gz`. With `encrypt = true`, the suffix is `.sql.enc`, or `.sql.gz.enc` when both are on. The checksum in the manifest is of that stored file: the gzip bytes, the ciphertext, or both. It is not a checksum of the inflated SQL. The encryption key is not written to the manifest, the log, or Slack. Reading an encrypted archive later, including `--restore-run` and `--drill`, requires `encrypt = true` and the same key file.

- Each execution creates a unique directory, so rerunning the tool on the same day does not overwrite earlier backups. SQL filenames also include a job sequence number to prevent collisions between source and database name combinations. `--only` starts numbering again at `001` for the databases included in that run.
- Uncompressed dumps are written to `.sql.partial` files. With `compress = true`, mysqldump's stdout is gzip-compressed as it arrives, so a second full copy of the plain SQL is not stored. The `.sql.gz.partial` file is finalized only after a complete inflate check. Encryption runs after that and replaces the plaintext or gzip input. Failed dumps remain as partial files and are never restored. A failure to store the completed file also counts as a job failure.
- The manifest records `sha256`, byte size, and phase timings for each archived dump. It also records, per source, the server version, `server_uuid`, whether binary logging is on, `gtid_executed`, and the binary log file and position when the server provides them. A denied or unavailable recovery query is stored as an error and does not fail the backup. GTID and binary logging may be null. Restoration recomputes the checksum first and refuses to continue when it differs. `--verify` checks the same value later without connecting to MySQL. When encryption is configured it also authenticates ciphertext after the checksum matches.
- `anomaly-check` defaults to `off`, so the first backup and an intentional cleanup keep working. `warn` or `fail` runs after the archive is stored and before restore or drill. It compares the new base-table count, and the stored byte size when the filename suffix is the same (`.sql`, `.sql.gz`, `.sql.enc`, or `.sql.gz.enc`), with the previous successful run of that source and database. The minimum is the previous value times `anomaly-min-percent`, rounded up. The new value is a drop only when it is strictly smaller, so 2 tables becoming 1 at 50 percent still passes, and 1 table becoming 0 does not. A missing count or a missing previous success skips that comparison. The job field `anomaly` is `disabled`, `ok`, `warn`, `failed`, or `skipped`. `warn` leaves the run successful. `fail` keeps the archive, skips restore and drill, and fails the run. The manifest schema stays 1. Retention does not require this field.
- Each execution records its results in `manifest.json` and `logs/scheduler.log`. Review these records alongside the SQL files.
- The `.mysqldump.lock` file prevents simultaneous executions using the same configuration directory. Do not manually delete the lock file while an execution is running.
- Automatic cleanup runs once, only after the current execution's backups, file storage, enabled restoration, and enabled scratch drill have all succeeded. A notification failure does not block cleanup. It considers only executions whose date directories are outside the retention period and whose manifests record complete success. Failed or incomplete executions, files from the previous storage layout, unrecorded files, and symbolic links are not automatically deleted. The default 30-day retention keeps the most recent 30 calendar dates, including today. Encrypted and gzip names are included. A backup does not delete the mirror.
- A backup does not delete failed runs. `--prune-failed` deletes expired failed and abandoned running runs under `sql_storage`, including partial files. It keeps successes and any run that contains an unrecognized file. It takes the lock, writes a log, and exits `0`, including when nothing was old enough to delete. `--list` prints their status and size. Set `compress = true` to store gzip data, and set `mirror-directory` to copy a run whose dumps and restores all succeeded. The mirror is checksum-verified as it is written. A failed copy is removed when that is possible, and the primary manifest records `mirror = failed`. `--prune-mirror` applies the same retention rules to `{mirror}/{YYYYMMDD}/{runId}/`. It takes the lock, writes a log, and refuses to run when `mirror-directory` is empty. It does not need checksum, drill, or anomaly fields, so older successful copies can still be removed. Exit `0` means the command finished, including when nothing was old enough to delete.

Dumps include stored procedures, functions, events, and triggers, and use `--set-gtid-purged=OFF`. The `--single-transaction` option provides a consistent read of InnoDB data. Nontransactional tables and schema changes during a dump have limitations. Databases are dumped sequentially, so snapshots of multiple databases are not guaranteed to represent the same point in time. See the [MySQL mysqldump documentation](https://dev.mysql.com/doc/refman/8.4/en/mysqldump.html) for these limitations.

This scheduler takes logical backups with `mysqldump`. That fits moderate databases and restores onto another server. It does not replace a physical backup tool such as Percona XtraBackup, and it does not ship binary logs. For a large database or point-in-time recovery, keep the binary logs outside this tool and use the file and position recorded in the manifest. Very large schemas can also make a single logical dump too slow or too big for the configured `process-timeout` and free disk.

`restore-drill` and `--drill` prove that a dump can be imported. The scratch database name is the source name plus `__drill`. A source name that would make the scratch name longer than 64 characters is refused. The drill rewrites only mysqldump's database statements (`DROP DATABASE`, `CREATE DATABASE`, `USE`, and the current-database comment). It then drops the scratch database. It does not drop the real database. Set `restore-drill` together with `restore-enabled` to do both during one backup. A failed drill fails the run. A missing table count does not, by itself, fail the drill. `restore-drill` uses the same loopback target, credentials, and allowlist rules as restoration.

## Windows Task Scheduler

1. Run `--check` and a manual backup using the Windows account that will run the scheduled task.
2. Create a task in Task Scheduler and set the desired schedule.
3. Set the action's **Program/script** to the absolute path of `mysqldump.bat`. To use a separate configuration directory, add `--config-dir="D:\MySQL Backups"` to the arguments.
4. Configure the task's multiple-instance policy so that it does not start a new instance while one is running. The tool also applies its own lock per configuration directory.
5. Check the task's last run result and `logs/scheduler.log`. Exit `0` is a full success. Exit `4` means the backup is usable and a notification failed. Exit `1` means the backup itself failed. A separate task can run `--health` and treat exit `5` as a failed newest attempt, or a stale or missing backup, including when the backup task is disabled. With `slack-url` set, that health failure is sent to Slack. Run `--prune-mirror` on its own schedule when the mirror should follow `retention-days`. Run `--prune-failed` on its own schedule to remove expired failed backups and partial files.

The batch file locates the PHP script through `%~dp0`, so you do not need to set a specific starting directory or add `cd`. It forwards arguments to PHP and returns PHP's exit code unchanged. By default, it uses `php.exe` from PATH. To select another PHP executable, set the task account's `PHP_BINARY` environment variable to its absolute path. On WSL or Linux, `mysqldump.sh` does the same and honors `PHP_BINARY`.

```powershell
# Select the PHP executable for a batch run from the current PowerShell session
$env:PHP_BINARY = 'C:\Tools\PHP 8.3\php.exe'
& .\mysqldump.bat --check
```

For Task Scheduler to use this variable, it must also be set in the environment of the account running the task. Do not include quotation marks in the environment variable's value itself.

## Configuration and file permissions

`database.ini` and `settings.ini` may contain passwords and webhooks, and SQL files contain source data. Restrict the configuration directory's Windows ACL so that only the scheduled task account and necessary administrators can access it. Do not place it in a publicly served web directory.

Database passwords are stored in temporary MySQL option files with restricted access, rather than passed as command-line arguments. These files are removed when execution ends. Grant the task account the required read and write access to the configuration directory, temporary directory, and backup storage. After an abnormal termination, such as a forced operating system shutdown, inspect temporary files and execution records.

Actual configuration files, SQL backups, logs, lock files, and `.env` files are excluded by `.gitignore`. Adding an already tracked secret file to `.gitignore` does not remove it from Git tracking. Remove it from tracking separately and rotate any exposed credentials.

## Migrating from the previous version

1. Stop the existing scheduled task and confirm that any active execution has finished.
2. Preserve a separate copy of the existing configuration and SQL backups.
3. Prepare PHP 8.3 or later and review configuration keys and database names against the examples. Replace manually shell-escaped passwords, such as those containing `^^`, with their actual values.
4. The previous version automatically restored dumps locally. In the new version, **restoration is disabled by default**. To continue restoring, explicitly set `restore-enabled = true`, local connection details, and `restore-databases[]`. Confirm that database names do not overlap across sources.
5. Use `--config-dir` instead of editing `$rootPath` in the PHP source or hardcoded paths in the batch file. Use an absolute path for scheduled runs.
6. Validate with `--check`, test backup and restoration manually in a dedicated environment, and then enable the scheduled task. The new storage layout uses a subdirectory and manifest for each execution. Manage backups from the previous layout separately; do not assume that automatic cleanup will remove them.

## Development checks

```powershell
php.exe -l .\MySQLDump.php
php.exe .\tests\run.php
```

Syntax checks and automated tests were run on Windows with PHP 8.3.25. MySQL 8.0.46 client option parsing was also checked without connecting to a server. The tests run without real database connections or network requests and do not replace backup and restoration testing against an actual server. Before deployment, verify restoration using your server version, account permissions, and data size.

## Optional MySQL round trip

`tests/mysql-roundtrip.php` is not part of `php tests/run.php`. It starts two MySQL 8 containers on `127.0.0.1:13306` (source) and `127.0.0.1:13307` (loopback restore target), with binary logging and GTID enabled and different server ids. It then runs a dump, a scratch drill, and `--restore-run` through the host `mysql` and `mysqldump` clients. The archived SQL is checked for the real mysqldump database header, and the manifest is checked for `server_uuid` and binary log fields.

If Docker or those clients are missing, the script prints a skip line and exits `0`. A failed round trip exits `1`. The containers are removed when the script finishes. The image is `mysql:8.0`.

```powershell
php.exe .\tests\mysql-roundtrip.php
```
