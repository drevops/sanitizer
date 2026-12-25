#!/usr/bin/env bash
#
# Checks good rules, then rules with a mistake, and exports with the good ones.
#
# Usage: playground/check-rules/run.sh [--no-pause]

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

step "Fill the database 'clinic' with invented data"
db <<'SQL'
DROP DATABASE IF EXISTS clinic;
CREATE DATABASE clinic;
USE clinic;

CREATE TABLE patient (id INT PRIMARY KEY, email VARCHAR(254), ward VARCHAR(50));
INSERT INTO patient VALUES (1, 'ruby@mail.example', 'East'), (2, 'felix@mail.example', 'West');

SELECT * FROM patient;
SQL

step "Check the good rules in sanitizer.yml"
cat playground/check-rules/sanitizer.yml
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" check db --config=playground/check-rules/sanitizer.yml --profile=good --host=127.0.0.1 --port="${address##*:}" --user=root --database=clinic
)

step "Check the rules with a mistake, which must end with exit code 2"
code=0
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" check db --config=playground/check-rules/sanitizer.yml --profile=mistake --host=127.0.0.1 --port="${address##*:}" --user=root --database=clinic
) || code=$?
echo "Exit code: ${code}"
[ "${code}" -eq 2 ]

step "Export the database with the good rules"
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" export db --config=playground/check-rules/sanitizer.yml --profile=good --host=127.0.0.1 --port="${address##*:}" --user=root --database=clinic playground/check-rules/dump.sql
)

step "Load the dump into the database 'clinic_sanitized'"
db <<< "DROP DATABASE IF EXISTS clinic_sanitized; CREATE DATABASE clinic_sanitized"
db clinic_sanitized < playground/check-rules/dump.sql

step "Compare the rows"
db <<'SQL'
SELECT b.id, b.email, a.email AS email_after, b.ward, a.ward AS ward_after FROM clinic.patient b LEFT JOIN clinic_sanitized.patient a USING (id);
SQL
