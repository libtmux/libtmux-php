#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
revision=$(git -C "$root" rev-parse --verify "HEAD^{commit}")
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
source_dir="$fixture/source"
artifacts="$fixture/artifacts"
mkdir "$artifacts" "$fixture/stage"

# The consumer harness belongs to the source commit, outside the distribution.
git clone --quiet --no-checkout --no-hardlinks "$root" "$source_dir"
git -C "$source_dir" checkout --quiet --detach "$revision"
echo "Consumer source $revision"
verify=(python3 "$source_dir/scripts/ci/verify-dist.py" "$source_dir" "$revision")

archive() {
    COMPOSER_ROOT_VERSION=dev-master composer --working-dir="$1" --no-plugins --no-scripts \
        archive --format=tar --dir="$artifacts" --file="$2"
}

git -C "$source_dir" archive --format=zip --prefix=libtmux-php/ -o "$artifacts/git.zip" "$revision"
"${verify[@]}" "$artifacts/git.zip" --prefix libtmux-php
git -C "$source_dir" archive --format=tar "$revision" | tar -xf - -C "$fixture/stage"
archive "$fixture/stage" composer
"${verify[@]}" "$artifacts/composer.tar"

update_args=(--no-dev --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts)
# Run the verifier with contributor dependencies, including on the real PHP floor.
tools_dir=${LIBTMUX_CONSUMER_TOOLS_DIR:-$fixture/tools}
if [[ ! -f "$tools_dir/vendor/autoload.php" ]]; then
    mkdir -p "$tools_dir"
    constraint=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["require-dev"]["symfony/process"];' "$source_dir/composer.json")
    composer --working-dir="$tools_dir" require --no-interaction --no-progress --no-plugins --no-scripts "symfony/process:$constraint"
fi
export LIBTMUX_CONTRIBUTOR_AUTOLOAD="$tools_dir/vendor/autoload.php"

for artifact in "$artifacts/git.zip" "$artifacts/composer.tar"; do
    app="$fixture/app-${artifact##*.}"
    mkdir "$app"
    php "$source_dir/scripts/consumer-manifest.php" "$source_dir/composer.json" "$app" "$artifact" "$revision"
    composer --working-dir="$app" update "${update_args[@]}"
    composer --working-dir="$app" check-platform-reqs --no-dev
    "${verify[@]}" "$app/vendor/libtmux/libtmux-php"
    cp "$source_dir/scripts/installed-consumer.php" "$app/run.php"
    php "$app/run.php" "$revision"
    php "$source_dir/scripts/examples.php" --app="$app"
    php "$source_dir/scripts/check-docs.php" --app="$app"
done

# Exercise direct archives once in the default consumer cell.
if [[ -n ${LIBTMUX_CONSUMER_PROCESS:-} ]]; then
    exit 0
fi
archive "$source_dir" clean
"${verify[@]}" "$artifacts/clean.tar"
composer --working-dir="$source_dir" install --no-dev --no-interaction --no-progress --no-scripts --no-plugins
printf '%s\n' 'QUALIFICATION=sample' > "$source_dir/.env"
printf '%s\n' '{}' > "$source_dir/auth.json"
mkdir -p "$source_dir/.cache/dist-control"
printf '%s\n' 'cache sample' > "$source_dir/.cache/dist-control/sample"
archive "$source_dir" prepared
"${verify[@]}" "$artifacts/prepared.tar"

reject_archive() {
    archive "$source_dir" control
    if "${verify[@]}" "$artifacts/control.tar" > "$fixture/control.log" 2>&1; then
        echo "Archive verifier accepted $1" >&2
        exit 1
    fi
    grep -F -- "$1" "$fixture/control.log"
}

printf '%s\n' '<?php' > "$source_dir/src/canary.php"
reject_archive "Unexpected package member 'src/canary.php'"
rm "$source_dir/src/canary.php"
printf '\n%s\n' 'modified tracked bytes' >> "$source_dir/README.md"
reject_archive "Contents or mode differ from Git for 'README.md'"

# The solver should refuse an application that explicitly disables 64-bit PHP.
app="$fixture/app-zip"
composer --working-dir="$app" config platform.php-64bit false
if composer --working-dir="$app" update "${update_args[@]}" --dry-run > "$fixture/platform.log" 2>&1; then
    echo 'Composer accepted the disabled 64-bit platform.' >&2
    exit 1
else
    [[ $? == 2 ]]
fi
grep -F 'requires php-64bit' "$fixture/platform.log"
