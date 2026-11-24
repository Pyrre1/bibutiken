#!/bin/bash
# Runs once, when the dev database volume is empty.
set -euo pipefail

run_sql() {
    mariadb --default-character-set=utf8mb4 -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"
}

for migration in /migrations/*.sql; do
    echo "Migration: $migration"
    run_sql < "$migration"
done

# Dev admin: dev / dev-password
run_sql <<'SQL'
INSERT INTO admin_users (username, password_hash) VALUES ('dev', '$2y$12$cSzO.fO7g9I9A9aXfUicDONfOPBBjoL35xpdObo.gPghhwqeAkJ8G');
SQL
