#!/usr/bin/env bash
set -euo pipefail

: "${LIBTMUX_TEST_TMUX:?Select the tmux binary under test}"
mode=${1:-locked}
time_dir=${RUNNER_TEMP:-${TMPDIR:-/tmp}}/libtmux-php-timings
mkdir -p "$time_dir"

measure() {
    local label=$1
    shift
    /usr/bin/time -v -o "$time_dir/$label.time" "$@"
}

uname -a
locale
git rev-parse HEAD
php -v
php -r 'exit(PHP_INT_SIZE === 8 ? 0 : 1);'
composer --version
"$LIBTMUX_TEST_TMUX" -V
sha256sum "$LIBTMUX_TEST_TMUX" "$(command -v php)"
release=$("$LIBTMUX_TEST_TMUX" -V)
measure validate composer validate --strict
git diff --check

if [[ $mode == floor ]]; then
    php -r 'exit(PHP_VERSION === "8.4.0" ? 0 : 1);'
    measure consumer-floor bash scripts/test-consumer.sh
    exit
fi

measure install composer install --prefer-dist --no-interaction --no-progress
measure platform composer check-platform-reqs --lock
composer show symfony/process
if [[ $mode != refusal ]]; then
    php -r 'require "vendor/autoload.php"; $s = LibTmux\Server::createPrivate(getenv("LIBTMUX_TEST_TMUX")); try { echo "Connected tmux daemon ", $s->snapshot()->release, PHP_EOL; } finally { $s->close(); }'
else
    for binary in "$LIBTMUX_TEST_OTHER_TMUX" "$LIBTMUX_TEST_FLOOR_TMUX"; do
        "$binary" -V
        sha256sum "$binary"
    done
fi
if [[ $mode == quality ]]; then
    measure check composer check
    measure benchmark php scripts/benchmark.php
    measure consumer bash scripts/test-consumer.sh
    measure consumer-with-symfony env LIBTMUX_CONSUMER_PROCESS='^7.4 || ^8.0' bash scripts/test-consumer.sh
    exit
fi
measure lint composer lint
measure analyse composer analyse
measure unit composer test
if [[ $release == 'tmux 3.3' ]]; then
    measure rejection vendor/bin/phpunit tests/Integration/AdmissionRejectionTest.php
    exit
fi
measure integration composer test:integration
measure examples composer examples
