#!/usr/bin/env bash

# Runs the script from the project directory and captures cron output.
set -euo pipefail

project_root="$(pushd -- "$(dirname -- "${BASH_SOURCE[0]}")" > /dev/null && pwd -P)"
umask 077
mkdir -p -m 700 -- "$project_root/data"
pushd -- "$project_root" > /dev/null
exec php bin/post-messages.php "$@" >> "$project_root/data/cron.log" 2>&1
