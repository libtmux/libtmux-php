#!/usr/bin/env bash
set -euo pipefail
if [[ $# != 2 ]]; then
    echo 'Usage: bash scripts/site/qualify.sh SHARED_DOCS_CHECKOUT FRESH_OUTPUT_DIRECTORY' >&2
    exit 2
fi
rg --version
jq --version
[[ $(rg -o --no-filename -c 'api-xref' <<< 'api-xref api-xref') == 2 ]]
port_root=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
producer_commit=$(git -C "$port_root" log -1 --format=%H -- scripts/site/export.php)
shallow=$(git -C "$port_root" rev-parse --path-format=absolute --git-path shallow)
if [[ -s "$shallow" ]] && grep -Fxq "$producer_commit" "$shallow"; then
    echo 'Fetch PHP history through the commit that introduced these exporter bytes.' >&2
    exit 2
fi
docs_base=$(realpath "$1")
output=$(realpath -m "$2")
jq --version
if [[ -e "$output" ]] && [[ ! -d "$output" || -n "$(ls -A -- "$output")" ]]; then
    echo 'Choose a new or empty output directory.' >&2
    exit 2
fi
mkdir -p "$output"
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
source_sha=$(git -C "$port_root" rev-parse HEAD)
git clone --quiet --no-checkout --no-hardlinks "$port_root" "$work/port"
git -C "$work/port" checkout --quiet --detach "$source_sha"
git -C "$work/port" remote set-url origin https://github.com/libtmux/libtmux-php.git
pins="$work/port/docs/site/workflows.json"
pin=$(node --input-type=module - "$pins" <<'NODE'
import { readFileSync } from 'node:fs'
import assert from 'node:assert/strict'
const pins = JSON.parse(readFileSync(process.argv[2], 'utf8'))
const sha = pins.builder.split('@')[1]
assert.match(sha, /^[0-9a-f]{40}$/)
assert.equal(pins.builder, 'libtmux/docs/.github/workflows/port-docs.yml@' + sha)
assert.equal(pins.publisher, 'libtmux/docs/.github/workflows/reusable-deploy.yml@' + sha)
assert.equal(pins.publish, false)
assert.equal(pins['publish-previews'], false)
assert.equal(pins['path-prefix'], 'php/latest')
console.log(sha)
NODE
)
git clone --quiet --no-checkout --no-hardlinks "$docs_base" "$work/docs"
cd "$work/docs"
bundle="$work/port/docs/site/shared-docs.bundle"
git bundle verify "$bundle"
git fetch --quiet "$bundle" refs/heads/php-qualification
[[ "$(git rev-parse FETCH_HEAD)" = "$pin" ]]
git checkout --quiet --detach "$pin"
git remote set-url origin https://github.com/libtmux/docs.git
export LIBTMUX_DOCS_PORT=php LIBTMUX_DOCS_PRIVATE_PHP=1 LIBTMUX_DOCS_CHECKOUT_PHP="$work/port"
export LIBTMUX_DOCS_SOURCE_SHA="$source_sha" LIBTMUX_DOCS_SOURCE_REF="$source_sha"
export LIBTMUX_DOCS_VERSION=latest LIBTMUX_DOCS_VERSION_KIND=trunk LIBTMUX_DOCS_IS_DEFAULT=true LIBTMUX_DOCS_LOCALE=en
export LIBTMUX_DOCS_SITE=http://localhost:8000 LIBTMUX_DOCS_OUT_DIR="$output/assembled" LIBTMUX_DOCS_CACHE="$work/shell-cache"
# build-site.sh invokes pnpm by name. Corepack selects the version in the shared package manifest.
mkdir -p "$work/bin"
if command -v corepack >/dev/null; then
    printf '#!/bin/sh\nexec corepack pnpm "$@"\n' > "$work/bin/pnpm"
    chmod +x "$work/bin/pnpm"
    export PATH="$work/bin:$PATH"
fi
pnpm install --offline --frozen-lockfile || pnpm install --frozen-lockfile
unset LIBTMUX_DOCS_INPUT_SNAPSHOT
node scripts/publication-provenance.mjs snapshot "$output/build-inputs.json" "$PWD"
export LIBTMUX_DOCS_INPUT_SNAPSHOT="$output/build-inputs.json"
node --input-type=module - "$work/build-port.sh" <<'NODE'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { writeFileSync } from 'node:fs'
const workflow = execFileSync('git', ['show', 'HEAD:.github/workflows/port-docs.yml'], { encoding: 'utf8' })
const step = /- name: Build this port's tree[\s\S]*?^        run: \|\n((?: {10}[^\n]*\n|\n)*)/m.exec(workflow)
assert(step && step[1].includes('./scripts/build-site.sh'), 'shared builder assembly step')
writeFileSync(process.argv[2], step[1].replace(/^ {10}/gm, ''))
NODE
PORT_CHECKOUT="$work/port" bash "$work/build-port.sh"
cp "$work/port/build/site/api.json" "$output/native-api.json"
cp site/src/data/api/php.json "$output/php-model.json"
cp site/src/data/api/php.nav.json "$output/php-nav.json"
cp site/src/data/api/php.paths.json "$output/php-paths.json"
cp site/src/data/example-sources.json "$output/example-sources.json"
cp site/src/data/port-guides/php.json "$output/guide-sources.json"
node --input-type=module -e "import { readFileSync, writeFileSync } from 'node:fs'; writeFileSync(process.argv[1], JSON.stringify(JSON.parse(readFileSync('site/src/data/home-examples.json')).php, null, 2))" "$output/home-example.json"
node "$work/port/scripts/site/verify.mjs" "$PWD" "$output" "$pin" "$source_sha"
python3 "$work/port/scripts/site/audit.py" "$output" "$work/port" "$PWD"
node scripts/check-nav.mjs
node scripts/check-canonicals.mjs "$output/assembled/en"
printf '%s\n' 'PHP native adapter, publisher and prefixes' 'PHP HTML links, sources, fields, signatures and examples' 'Shared navigation and canonicals' > "$output/shared-checks.txt"
for check in check-nav check-source-links check-canonicals check-xrefs check-type-links verify-destinations verify-api-destinations; do
    env -u LIBTMUX_DOCS_PRIVATE_PHP -u LIBTMUX_DOCS_PORT -u LIBTMUX_DOCS_SOURCE_SHA node "scripts/$check.negative.mjs"
    printf '%s\n' "$check.negative.mjs" >> "$output/shared-checks.txt"
done
env -u LIBTMUX_DOCS_PRIVATE_PHP -u LIBTMUX_DOCS_PORT -u LIBTMUX_DOCS_SOURCE_SHA LIBTMUX_DOCS_TEST_SITE="$output/assembled" node site/node_modules/vitest/vitest.mjs run --root site --maxWorkers=1 test/link-checker.outer.test.ts test/publication-provenance.test.ts test/deploy-workflow.test.ts
printf '%s\n' 'link-checker.outer.test.ts' 'publication-provenance.test.ts' 'deploy-workflow.test.ts' >> "$output/shared-checks.txt"
node scripts/check-xrefs.mjs "$output/assembled/en" --update --floor "$output/xrefs.json"
node scripts/check-type-links.mjs "$output/assembled/en" --update --force --ceiling "$output/type-links.json"
node scripts/check-type-links.mjs "$output/assembled/en" --list > "$output/type-links-report.txt"
node --input-type=module - "$output" <<'NODE'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
const json = (p) => JSON.parse(readFileSync(p, 'utf8'))
const out = process.argv[2]
const floor = json('scripts/xref-floor.json').php
const ceiling = json('scripts/type-links-ceiling.json').php
assert(floor > 0 && json(out + '/xrefs.json').php >= floor, 'PHP cross-reference floor')
assert(Number.isInteger(ceiling) && json(out + '/type-links.json').php <= ceiling, 'PHP unresolved-type ceiling')
NODE
printf '%s\n' 'PHP cross-reference floor and unresolved-type ceiling' >> "$output/shared-checks.txt"
