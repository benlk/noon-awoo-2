#!/usr/bin/env bash

# Builds production dependencies for the configured Composer platform and copies the application.
set -euo pipefail

project_root="$(pushd -- "$(dirname -- "${BASH_SOURCE[0]}")" > /dev/null && pwd -P)"
if [[ ! -f "$project_root/.deploy.env" ]]; then
	printf '%s\n' 'Create .deploy.env with DEPLOY_DESTINATION before deploying.' >&2
	exit 1
fi
# This file is trusted Bash configuration, not a general dotenv parser.
source "$project_root/.deploy.env"
: "${DEPLOY_DESTINATION:?Set DEPLOY_DESTINATION in .deploy.env}"
destination="$DEPLOY_DESTINATION"
stage_dir="$(mktemp -d)"

# Remove only the staging directory created by this script.
cleanup() {
	rm -rf -- "$stage_dir"
}
trap cleanup EXIT

# Stage included paths without copying local secrets, state, or dependencies.
rsync -rlm \
	--exclude='/.env' \
	--exclude='/.deploy.env' \
	--exclude='/data/***' \
	--exclude='/.git/***' \
	--exclude='/vendor/***' \
	--exclude='/config/messages.json' \
	--include='*/' \
	--include-from="$project_root/.deploy_includes" \
	--exclude='*' \
	-- "$project_root/" "$stage_dir/"

if [[ ! -f "$stage_dir/composer.json" || ! -f "$stage_dir/composer.lock" ]]; then
	printf '%s\n' '.deploy_includes must include composer.json and composer.lock.' >&2
	exit 1
fi
if [[ -e "$stage_dir/.env" || -L "$stage_dir/.env" \
	|| -e "$stage_dir/.deploy.env" || -L "$stage_dir/.deploy.env" \
	|| -e "$stage_dir/data" || -L "$stage_dir/data" \
	|| -e "$stage_dir/config/messages.json" || -L "$stage_dir/config/messages.json" ]]; then
	printf '%s\n' 'Deployment includes must not contain environment files, data, or config/messages.json.' >&2
	exit 1
fi
if [[ -n "$(find "$stage_dir" -type l -print -quit)" ]]; then
	printf '%s\n' 'Deployment includes must not contain symbolic links.' >&2
	exit 1
fi

(
	pushd -- "$stage_dir" > /dev/null
	composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
)

rsync -rl -e ssh -- "$stage_dir/" "$destination/"
