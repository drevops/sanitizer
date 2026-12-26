# shellcheck shell=bash
#
# Helpers for the scenarios. A scenario sources this file with its own options.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

output=playground/output
config="${output}/$(basename "$0" .sh).yml"
no_pause="${1:-}"

# Print the title of a step, after a pause.
step() {
  if [ "${no_pause}" != "--no-pause" ]; then read -r -p "Press Enter to continue."; fi
  printf '\n=== %s\n\n' "$1"
}

# Start the database server and find the port that Docker picked for it.
start_server() {
  docker compose --file playground/compose.yml up --detach --wait
  port="$(docker compose --file playground/compose.yml port database 3306)"
  port="${port##*:}"
}

# Write the configuration from standard input to a file, and show it.
write_config() {
  mkdir -p "${output}"
  tee "${config}"
}

# Run the SQL from standard input. An argument names the database.
db() {
  docker compose --file playground/compose.yml exec -T --env MYSQL_PWD=root database mysql --table "$@"
}

# Print and run a Sanitizer command, such as "export db", on a database.
sanitizer() {
  local command="$1 $2" database="$3"
  shift 3

  (
    set -x
    # shellcheck disable=SC2086
    SANITIZER_DB_PASSWORD=root "${SANITIZER:-bin/sanitizer}" ${command} --config="${config}" --host=127.0.0.1 --port="${port}" --user=root --database="${database}" "$@"
  )
}

# Load a dump into a new database.
load() {
  db <<< "DROP DATABASE IF EXISTS $1; CREATE DATABASE $1"
  db "$1" < "$2"
}
