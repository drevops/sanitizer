#!/usr/bin/env bash
#
# Sanitizes the tables of a web shop with the project's own rules.
#
# Usage: playground/own-rules/run.sh [--no-pause]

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

step "Fill the database 'shop' with invented data"
db <<'SQL'
DROP DATABASE IF EXISTS shop;
CREATE DATABASE shop;
USE shop;

CREATE TABLE customer (id INT PRIMARY KEY, name VARCHAR(100), email VARCHAR(254), phone VARCHAR(30), notes TEXT, city VARCHAR(100));
INSERT INTO customer VALUES
  (1, 'Ava Lindstrom', 'ava@mail.example', '+61 491 570 006', 'Call after 5 pm', 'Melbourne'),
  (2, 'Noah Park', 'noah@mail.example', '+61 491 570 156', 'Has a dog', 'Hobart');

CREATE TABLE payment (id INT PRIMARY KEY, card_holder VARCHAR(100), amount DECIMAL(8, 2), status VARCHAR(20));
INSERT INTO payment VALUES (1, 'A LINDSTROM', 49.90, 'paid'), (2, 'N PARK', 120.00, 'failed'), (3, 'N PARK', 120.00, 'paid');

SELECT * FROM customer;
SELECT * FROM payment;
SQL

step "Export it with the rules in sanitizer.yml"
cat playground/own-rules/sanitizer.yml
(
  set -x
  SANITIZER_DB_PASSWORD=root "${sanitizer}" export db --config=playground/own-rules/sanitizer.yml --host=127.0.0.1 --port="${address##*:}" --user=root --database=shop playground/own-rules/dump.sql
)

step "Load the dump into the database 'shop_sanitized'"
db <<< "DROP DATABASE IF EXISTS shop_sanitized; CREATE DATABASE shop_sanitized"
db shop_sanitized < playground/own-rules/dump.sql

step "Compare the rows. Payment 2 is gone, so it is NULL"
db <<'SQL'
SELECT b.id, b.name, a.name AS name_after, b.email, a.email AS email_after FROM shop.customer b LEFT JOIN shop_sanitized.customer a USING (id);
SELECT b.id, b.phone, a.phone AS phone_after, b.notes, a.notes AS notes_after, b.city, a.city AS city_after FROM shop.customer b LEFT JOIN shop_sanitized.customer a USING (id);
SELECT b.id, b.card_holder, a.card_holder AS card_holder_after, b.amount, a.amount AS amount_after, b.status, a.status AS status_after FROM shop.payment b LEFT JOIN shop_sanitized.payment a USING (id);
SQL
