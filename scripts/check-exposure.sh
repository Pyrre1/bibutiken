#!/bin/bash
# Checks that secrets and source files are not reachable over HTTP.
# Usage: scripts/check-exposure.sh <base-url>   e.g. https://example.se
# Every path must answer 403 or 404. Run after every deploy.
set -euo pipefail

if [ $# -ne 1 ]; then
    echo "Usage: $0 <base-url>" >&2
    exit 2
fi

base_url="${1%/}"
request_timeout_seconds=10

# Folders and real files: a folder can answer 403 while a file inside it is still served.
protected_paths=(
    /.env
    /.env.example
    /.git/
    /.git/HEAD
    /.git/config
    /app/
    /app/Core/init.php
    /app/Core/Database.php
    /config/
    /config/config.php
    /vendor/
    /vendor/autoload.php
    /vendor/composer/installed.json
    /db/
    /db/001_init_schema.sql
    /composer.json
    /composer.lock
    /docker-compose.yml
)

failures=0
for path in "${protected_paths[@]}"; do
    # No -L: a redirect is reported as-is, not followed.
    status=$(curl -s -o /dev/null -w '%{http_code}' --max-time "$request_timeout_seconds" "$base_url$path" || true)
    case "$status" in
        403|404) echo "ok    $status $path" ;;
        000) echo "ERROR no answer $path" ; failures=$((failures + 1)) ;;
        *) echo "FAIL  $status $path" ; failures=$((failures + 1)) ;;
    esac
done

if [ "$failures" -ne 0 ]; then
    echo "$failures path(s) not blocked." >&2
    exit 1
fi
echo "All ${#protected_paths[@]} paths blocked."
