#!/usr/bin/env bash
#
# Sanitizes the users, comments and sessions of a Drupal site with the preset.
#
# Usage: playground/drupal-preset/run.sh [--no-pause]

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

step "Fill the database 'drupal' with invented data"
db <<'SQL'
DROP DATABASE IF EXISTS drupal;
CREATE DATABASE drupal;
USE drupal;

CREATE TABLE users_field_data (uid INT PRIMARY KEY, name VARCHAR(60), mail VARCHAR(254), init VARCHAR(254), pass VARCHAR(255));
INSERT INTO users_field_data VALUES
  (0, '', NULL, NULL, NULL),
  (1, 'admin', 'olivia@mail.example', 'olivia@old.example', '$2y$10$invented-hash-1'),
  (2, 'liam', 'liam@mail.example', 'liam@mail.example', '$2y$10$invented-hash-2');

CREATE TABLE comment_field_data (cid INT PRIMARY KEY, uid INT, subject VARCHAR(64), name VARCHAR(60), mail VARCHAR(254), homepage VARCHAR(255));
INSERT INTO comment_field_data VALUES
  (1, 0, 'Great article', 'Mia Visitor', 'mia@mail.example', 'https://mia.example'),
  (2, 2, 'I agree', 'liam', NULL, NULL);

CREATE TABLE sessions (sid VARCHAR(128) PRIMARY KEY, uid INT, hostname VARCHAR(128));
INSERT INTO sessions VALUES ('invented-session-1', 1, '192.0.2.10'), ('invented-session-2', 2, '192.0.2.20');

SELECT * FROM users_field_data;
SELECT * FROM comment_field_data;
SELECT * FROM sessions;
SQL

step "Export it with the rules in sanitizer.yml"
cat playground/drupal-preset/sanitizer.yml
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" export db --config=playground/drupal-preset/sanitizer.yml --host=127.0.0.1 --port="${address##*:}" --user=root --database=drupal playground/drupal-preset/dump.sql
)

step "Load the dump into the database 'drupal_sanitized'"
db <<< "DROP DATABASE IF EXISTS drupal_sanitized; CREATE DATABASE drupal_sanitized"
db drupal_sanitized < playground/drupal-preset/dump.sql

step "Compare the rows. The sessions are gone, so they are NULL"
db <<'SQL'
SELECT b.uid, b.name, a.name AS name_after, b.mail, a.mail AS mail_after, b.init, a.init AS init_after FROM drupal.users_field_data b LEFT JOIN drupal_sanitized.users_field_data a USING (uid);
SELECT b.uid, b.pass, a.pass AS pass_after FROM drupal.users_field_data b LEFT JOIN drupal_sanitized.users_field_data a USING (uid);
SELECT b.cid, b.subject, a.subject AS subject_after, b.name, a.name AS name_after FROM drupal.comment_field_data b LEFT JOIN drupal_sanitized.comment_field_data a USING (cid);
SELECT b.cid, b.mail, a.mail AS mail_after, b.homepage, a.homepage AS homepage_after FROM drupal.comment_field_data b LEFT JOIN drupal_sanitized.comment_field_data a USING (cid);
SELECT b.sid, a.sid AS sid_after, b.hostname, a.hostname AS hostname_after FROM drupal.sessions b LEFT JOIN drupal_sanitized.sessions a USING (sid);
SQL
