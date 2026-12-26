#!/usr/bin/env bash
#
# Checks good rules, then rules with a mistake, and exports with the good ones.

source "$(dirname "$0")/helper.sh"

step "Start the database server"
start_server

step "Write the configuration"
write_config <<'YAML'
sanitizer:
  profile: good

profiles:
  good:
    db:
      gdpr_dump:
        tables:
          patient:
            converters:
              email:
                converter: randomizeEmail
          # No table has this name. That isn't an error, but the check lists it.
          appointment:
            truncate: true

  # The same rule with a mistake: the column is "email", not "mail".
  mistake:
    db:
      gdpr_dump:
        tables:
          patient:
            converters:
              mail:
                converter: randomizeEmail
YAML

step "Fill the database 'clinic' with invented data"
db <<'SQL'
DROP DATABASE IF EXISTS clinic;
CREATE DATABASE clinic;
USE clinic;

CREATE TABLE patient (id INT PRIMARY KEY, email VARCHAR(254), ward VARCHAR(50));
INSERT INTO patient VALUES (1, 'ruby@mail.example', 'East'), (2, 'felix@mail.example', 'West');

SELECT * FROM patient;
SQL

step "Check the good rules"
sanitizer check db clinic --profile=good

step "Check the rules with a mistake, which must end with exit code 2"
code=0
sanitizer check db clinic --profile=mistake || code=$?
echo "Exit code: ${code}"
[ "${code}" -eq 2 ]

step "Export a sanitized dump with the good rules"
sanitizer export db clinic --profile=good "${output}/clinic.sql"

step "Load the dump into the database 'clinic_sanitized'"
load clinic_sanitized "${output}/clinic.sql"

step "Compare the rows"
db <<'SQL'
SELECT b.id, b.email, a.email AS email_after, b.ward, a.ward AS ward_after FROM clinic.patient b LEFT JOIN clinic_sanitized.patient a USING (id);
SQL
