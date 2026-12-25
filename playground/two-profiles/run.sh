#!/usr/bin/env bash
#
# Sanitizes 2 databases with the 2 profiles of 1 configuration file.
#
# Usage: playground/two-profiles/run.sh [--no-pause]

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

step "Fill the databases 'newsletter' and 'helpdesk' with invented data"
db <<'SQL'
DROP DATABASE IF EXISTS newsletter;
CREATE DATABASE newsletter;
CREATE TABLE newsletter.subscriber (id INT PRIMARY KEY, email VARCHAR(254), topic VARCHAR(50));
INSERT INTO newsletter.subscriber VALUES (1, 'zoe@mail.example', 'Gardening'), (2, 'ethan@mail.example', 'Cooking');
SELECT * FROM newsletter.subscriber;

DROP DATABASE IF EXISTS helpdesk;
CREATE DATABASE helpdesk;
CREATE TABLE helpdesk.ticket (id INT PRIMARY KEY, requester VARCHAR(100), message TEXT, status VARCHAR(20));
INSERT INTO helpdesk.ticket VALUES (1, 'Isla Novak', 'My order never arrived', 'open'), (2, 'Leo Marsh', 'Please delete my account', 'closed');
SELECT * FROM helpdesk.ticket;
SQL

step "Export each database with its own profile in sanitizer.yml"
cat playground/two-profiles/sanitizer.yml
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" export db --config=playground/two-profiles/sanitizer.yml --profile=newsletter --host=127.0.0.1 --port="${address##*:}" --user=root --database=newsletter playground/two-profiles/dump-newsletter.sql
  SANITIZER_DB_PASSWORD=root "${sanitizer}" export db --config=playground/two-profiles/sanitizer.yml --profile=helpdesk --host=127.0.0.1 --port="${address##*:}" --user=root --database=helpdesk playground/two-profiles/dump-helpdesk.sql
)

step "Load the dumps into 'newsletter_sanitized' and 'helpdesk_sanitized'"
db <<< "DROP DATABASE IF EXISTS newsletter_sanitized; CREATE DATABASE newsletter_sanitized"
db <<< "DROP DATABASE IF EXISTS helpdesk_sanitized; CREATE DATABASE helpdesk_sanitized"
db newsletter_sanitized < playground/two-profiles/dump-newsletter.sql
db helpdesk_sanitized < playground/two-profiles/dump-helpdesk.sql

step "Compare the rows"
db <<'SQL'
SELECT b.id, b.email, a.email AS email_after, b.topic, a.topic AS topic_after FROM newsletter.subscriber b LEFT JOIN newsletter_sanitized.subscriber a USING (id);
SELECT b.id, b.requester, a.requester AS requester_after, b.message, a.message AS message_after, b.status, a.status AS status_after FROM helpdesk.ticket b LEFT JOIN helpdesk_sanitized.ticket a USING (id);
SQL
