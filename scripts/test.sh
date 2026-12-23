#!/bin/bash
# Runs all tests, including database tests, against the running bibdev stack.
set -euo pipefail

project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

docker run --rm --network bibdev_default \
    -u "$(id -u):$(id -g)" \
    --env-file "$project_dir/docker/dev/dev.env" -e DB_HOST=mariadb \
    -e TEST_BASE_URL=http://php \
    -v "$project_dir:/app" -w /app \
    bibdev-php php vendor/bin/phpunit --fail-on-skipped "$@"
