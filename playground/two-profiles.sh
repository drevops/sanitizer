#!/usr/bin/env bash
#
# Sanitizes 2 databases with the 2 profiles of 1 configuration file.

source "$(dirname "$0")/helper.sh"

step "Start the database server"
start_server

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  # The profile of a run without the --profile option.
  profile: newsletter

profiles:
  newsletter:
    db:
      gdpr_dump:
        tables:
          subscriber:
            converters:
              email:
                converter: randomizeEmail

  helpdesk:
    db:
      gdpr_dump:
        tables:
          ticket:
            converters:
              requester:
                converter: setValue
                parameters: {value: Requester}
              message:
                converter: anonymizeText
YAML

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

step "Export each database with its own profile"
sanitizer export db newsletter --profile=newsletter "${output}/newsletter.sql"
sanitizer export db helpdesk --profile=helpdesk "${output}/helpdesk.sql"

step "Load the dumps into 'newsletter_sanitized' and 'helpdesk_sanitized'"
load newsletter_sanitized "${output}/newsletter.sql"
load helpdesk_sanitized "${output}/helpdesk.sql"

step "Compare the rows"
db <<'SQL'
SELECT b.id, b.email, a.email AS email_after, b.topic, a.topic AS topic_after FROM newsletter.subscriber b LEFT JOIN newsletter_sanitized.subscriber a USING (id);
SELECT b.id, b.requester, a.requester AS requester_after, b.message, a.message AS message_after, b.status, a.status AS status_after FROM helpdesk.ticket b LEFT JOIN helpdesk_sanitized.ticket a USING (id);
SQL
