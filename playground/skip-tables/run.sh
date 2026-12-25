#!/usr/bin/env bash
#
# Skips tables with the --structure-tables and --exclude-tables options.
#
# Usage: playground/skip-tables/run.sh [--no-pause]

set -euo pipefail
cd "$(dirname "$0")/../.."

sanitizer="${SANITIZER:-bin/sanitizer}"
no_pause="${1:-}"

step() {
  if [ "${no_pause}" != "--no-pause" ]; then read -r -p "Press Enter to continue."; fi
  printf '\n=== %s\n\n' "$1"
}

db() {
  docker compose --file playground/compose.yml exec -T --env MYSQL_PWD=root database mysql --table "$@"
}

step "Start the database server"
docker compose --file playground/compose.yml up --detach --wait
address="$(docker compose --file playground/compose.yml port database 3306)"

step "Fill the database 'members' with invented data"
db <<'SQL'
DROP DATABASE IF EXISTS members;
CREATE DATABASE members;
USE members;

CREATE TABLE member (id INT PRIMARY KEY, email VARCHAR(254));
INSERT INTO member VALUES (1, 'grace@mail.example'), (2, 'oscar@mail.example');

CREATE TABLE access_log (id INT PRIMARY KEY, ip VARCHAR(45), path VARCHAR(255));
INSERT INTO access_log VALUES (1, '192.0.2.30', '/account'), (2, '192.0.2.40', '/login');

CREATE TABLE cache_page (cid VARCHAR(100) PRIMARY KEY, data TEXT);
INSERT INTO cache_page VALUES ('/account', 'Hello, grace@mail.example');

CREATE TABLE legacy_member (id INT PRIMARY KEY, email VARCHAR(254));
INSERT INTO legacy_member VALUES (1, 'grace@old.example');

SHOW TABLES;
SELECT * FROM member;
SELECT * FROM access_log;
SELECT * FROM cache_page;
SELECT * FROM legacy_member;
SQL

step "Export it without the rows of the log and the cache, and without the legacy table"
cat playground/skip-tables/sanitizer.yml
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" export db --config=playground/skip-tables/sanitizer.yml --host=127.0.0.1 --port="${address##*:}" --user=root --database=members --structure-tables='access_log,cache_*' --exclude-tables='legacy_*' playground/skip-tables/dump.sql
)

step "Load the dump into the database 'members_sanitized'"
db <<< "DROP DATABASE IF EXISTS members_sanitized; CREATE DATABASE members_sanitized"
db members_sanitized < playground/skip-tables/dump.sql

step "Compare the tables and the rows. What is gone is NULL"
db <<'SQL'
SELECT b.table_name AS table_before, a.table_name AS table_after FROM information_schema.tables b LEFT JOIN information_schema.tables a ON a.table_schema = 'members_sanitized' AND a.table_name = b.table_name WHERE b.table_schema = 'members';
SELECT b.id, b.email, a.email AS email_after FROM members.member b LEFT JOIN members_sanitized.member a USING (id);
SELECT b.id, b.ip, a.ip AS ip_after, b.path, a.path AS path_after FROM members.access_log b LEFT JOIN members_sanitized.access_log a USING (id);
SELECT b.cid, b.data, a.data AS data_after FROM members.cache_page b LEFT JOIN members_sanitized.cache_page a USING (cid);
SQL
