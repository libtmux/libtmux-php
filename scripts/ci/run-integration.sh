#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
cd "$root"

jobs=$(nproc 2>/dev/null || echo 2)
mapfile -t test_files < <(
    find tests/Integration -maxdepth 1 -type f -name '*Test.php' ! -name 'AdmissionRejectionTest.php' -printf '%s\t%p\n' \
        | sort -rn -k1,1 \
        | cut -f2-
)
if [[ ${#test_files[@]} -eq 0 ]]; then
    echo 'No integration test files found.' >&2
    exit 1
fi

log_dir=$(mktemp -d)
trap 'rm -rf -- "$log_dir"' EXIT

run_one() {
    local file=$1
    local name
    name=$(basename "$file" .php)
    if php -d memory_limit=-1 vendor/bin/phpunit --no-coverage --do-not-cache-result --exclude-group unsupported-daemon "$file" > "$log_dir/$name.log" 2>&1; then
        printf 'PASS %s\n' "$name"
        return 0
    else
        local rc=$?
        printf 'FAIL %s (exit %d)\n' "$name" "$rc" >&2
        cat "$log_dir/$name.log" >&2
        return "$rc"
    fi
}
export -f run_one
export log_dir

printf '%s\0' "${test_files[@]}" | xargs -0 -n 1 -P "$jobs" bash -c 'run_one "$1"' _
