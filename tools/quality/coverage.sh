#!/usr/bin/env bash
# Measure both revisions with the same PHP, PCOV and source filters.
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$root"
base="${1:-}"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export APP_DB_TYPE=sqlite XDEBUG_MODE=off

measure() (
    cd "$1"
    php _vendor/bin/codecept build --config=_tests/codeception.yml --no-interaction
    php -d pcov.directory="$PWD" -d memory_limit=1536M _vendor/bin/codecept run --config=_tests/codeception.yml \
        --no-interaction --no-colors unit,integration \
        -o 'coverage: enabled: true' -o 'coverage: show_uncovered: true' \
        -o 'coverage: include: [../_include/src, ../_include/admin-yard/src, ../_extensions]' \
        --disable-coverage-php --coverage-xml=coverage.xml >"$work/$2.log" 2>&1 || {
        tail -80 "$work/$2.log"
        exit 1
    }
    tail -5 "$work/$2.log"
    test -s _tests/_output/coverage.xml
)

php -r 'if (!extension_loaded("pcov") || !ini_get("pcov.enabled")) {fwrite(STDERR, "PCOV must be enabled.\n"); exit(1);}'
measure "$root" current
reports=(_tests/_output/coverage.xml)
# A branch's first push has no previous head. Compare it to the fork point if available.
if [[ "$base" =~ ^0{40}$ ]]; then
    base="$(git merge-base HEAD origin/main || git rev-parse --verify HEAD^ || true)"
fi
if [[ -n "$base" ]]; then
    [[ "$base" =~ ^[0-9a-f]{40}$ ]] || { echo "Invalid comparison commit" >&2; exit 1; }
    if ! git cat-file -e "$base^{commit}" 2>/dev/null; then
        # A force push can leave the old tip unreachable from the fetched refs.
        echo "Previous tip unavailable, comparing against the first parent."
        base="$(git rev-parse --verify HEAD^)"
    fi
    echo "Measuring comparison commit $base"
    mkdir "$work/base"
    git archive "$base" | tar -xf - -C "$work/base"
    composer install --working-dir="$work/base" --prefer-dist --no-interaction --no-progress
    measure "$work/base" base
    reports+=("$work/base/_tests/_output/coverage.xml")
fi
php tools/quality/check-coverage.php "${reports[@]}"
