#!/usr/bin/env bash
#
# Removes the database server and the files of the playground.

set -euo pipefail
cd "$(dirname "$0")"

docker compose --file compose.yml down --volumes
rm -rf output
