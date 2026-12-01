#!/usr/bin/env bash
#
# Lints every shipped PHP file on a real PHP 8.0 (F2).
#
# The plugin declares `Requires PHP: 8.0` (plugin/we-cache.php), so a file that
# only parses on 8.1 or later is a fatal error for the whole site: WordPress
# cannot load a plugin whose main file does not compile, and the drop-in runs
# even earlier -- a parse error there is a blank page with no admin to fix it.
#
# `composer test` runs on this machine's PHP (8.4 here), which happily accepts
# syntax older releases reject. `never` as a return type is exactly that trap: it
# arrived in 8.1 and was used by the drop-in until this check existed.
#
# The gate compiles every file with the oldest supported interpreter, inside the
# official image, with the source mounted read-only: nothing is written.
#
#   bash scripts/lint-php80.sh              # plugin/ and drop-in/
#   docker must be running
#
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${WE_CACHE_PHP80_IMAGE:-php:8.0-cli}"

if ! docker version --format '{{.Server.Version}}' >/dev/null 2>&1; then
	printf 'lint-php80: Docker is not running (needed for %s)\n' "$IMAGE" >&2
	exit 2
fi

# Windows drive paths (C:/...) are what Docker Desktop expects for -v; convert the
# git-bash POSIX form when it shows up.
case "$ROOT" in
	/[a-zA-Z]/*)
		ROOT="$(printf '%s' "$ROOT" | sed -E 's#^/([a-zA-Z])/#\1:/#')"
		;;
esac

MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*' docker run --rm -v "$ROOT:/src:ro" -w /src "$IMAGE" sh -c '
set -u
fail=0
count=0

for dir in plugin drop-in; do
	[ -d "$dir" ] || continue

	# vendor/ is the development tree (Composer); vendor-prefixed/ does ship.
	find "$dir" -name "*.php" -not -path "*/vendor/*" -not -path "*/node_modules/*" -print | sort | while IFS= read -r file; do
		if ! output=$(php -l "$file" 2>&1); then
			printf "%s\n" "$output"
			printf "lint-php80: FAIL %s\n" "$file"
			exit 1
		fi
		printf "."
	done || fail=1

	for file in $(find "$dir" -name "*.php" -not -path "*/vendor/*" -not -path "*/node_modules/*" -print); do
		count=$((count + 1))
	done
done

printf "\n"

if [ "$fail" -ne 0 ]; then
	printf "lint-php80: at least one file does not compile on PHP 8.0\n" >&2
	exit 1
fi

printf "lint-php80: %s files compile on PHP 8.0\n" "$count"
' || exit 1
