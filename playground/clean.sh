#!/usr/bin/env bash
#
# Removes the database server and the files of the playground.

set -euo pipefail
cd "$(dirname "$0")"

# The files scenarios work without Docker, so remove their output first.
rm -rf output
docker compose --file compose.yml down --volumes
