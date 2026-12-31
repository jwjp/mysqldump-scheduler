#!/bin/sh
# Run the scheduler from WSL, Linux, or macOS. Exit with PHP's status.
set -eu
script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
php_bin=${PHP_BINARY:-php}
exec "$php_bin" "$script_dir/MySQLDump.php" "$@"
