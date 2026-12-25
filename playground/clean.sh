#!/usr/bin/env bash
#
# Removes the database server and the dumps of the playground.

set -euo pipefail
cd "$(dirname "$0")"

docker compose down --volumes
rm -f ./*/dump*.sql
