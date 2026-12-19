#!/usr/bin/env bash
# Run from the repository root after building a single release.
set -euo pipefail

archives=(dist/release/register-*.zip)
if [[ ${#archives[@]} -ne 1 || ! -s "${archives[0]}" ]]; then
    echo "Expected exactly one non-empty release ZIP in dist/release." >&2
    exit 1
fi

export APP_DB_TYPE=sqlite REGISTER_TEST_RELEASE_ZIP="$PWD/${archives[0]}"
php _vendor/bin/codecept build --config=_tests/codeception.yml --no-interaction
for suite in BackupRestoreCest UpdateRecoveryCest; do
    php _vendor/bin/codecept run --config=_tests/codeception.yml --no-interaction integration "$suite.php"
done
