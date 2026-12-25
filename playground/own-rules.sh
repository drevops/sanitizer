#!/usr/bin/env bash
#
# Sanitizes the tables of a web shop with the project's own rules.

source "$(dirname "$0")/helper.sh"

step "Start the database server"
start_server

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  profile: shop

profiles:
  shop:
    db:
      gdpr_dump:
        tables:
          customer:
            converters:
              # Every customer gets an address of their own, built from the ID.
              email:
                converter: chain
                parameters:
                  converters:
                    - converter: fromContext
                      parameters: {key: row_data.id}
                    - converter: prependText
                      parameters: {value: 'customer+'}
                    - converter: appendText
                      parameters: {value: '@localhost.localdomain'}
              name:
                converter: anonymizeText
              phone:
                converter: randomizeNumber
              notes:
                converter: setNull

          payment:
            # Failed payments are left out of the dump.
            where: "status <> 'failed'"
            converters:
              card_holder:
                converter: setValue
                parameters: {value: Test Customer}
YAML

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

step "Export a sanitized dump"
sanitizer export db shop "${output}/shop.sql"

step "Load the dump into the database 'shop_sanitized'"
load shop_sanitized "${output}/shop.sql"

step "Compare the rows. Payment 2 is gone, so it is NULL"
db <<'SQL'
SELECT b.id, b.name, a.name AS name_after, b.email, a.email AS email_after FROM shop.customer b LEFT JOIN shop_sanitized.customer a USING (id);
SELECT b.id, b.phone, a.phone AS phone_after, b.notes, a.notes AS notes_after, b.city, a.city AS city_after FROM shop.customer b LEFT JOIN shop_sanitized.customer a USING (id);
SELECT b.id, b.card_holder, a.card_holder AS card_holder_after, b.amount, a.amount AS amount_after, b.status, a.status AS status_after FROM shop.payment b LEFT JOIN shop_sanitized.payment a USING (id);
SQL
