#!/usr/bin/env bash
set -euo pipefail

prefix=${1:?Pass an absolute installation prefix}
source_dir=$(mktemp -d)
trap 'rm -rf -- "$source_dir"' EXIT
cd "$source_dir"

# PHP's 8.4.0 Git tag predates the first 8.4 distribution on php.net.
revision=b437f2b32eb364c9496d24abcc734272e5c9c980
curl --fail --silent --show-error --location --retry 2 \
    "https://codeload.github.com/php/php-src/tar.gz/$revision" |
    tar --extract --gzip --strip-components=1
./buildconf --force
./configure --prefix="$prefix" --disable-all --enable-cli \
    --disable-cgi --disable-phpdbg --enable-ctype --enable-filter \
    --enable-phar --enable-tokenizer --with-iconv --with-openssl --with-zlib
jobs=$(nproc 2>/dev/null || echo 2)
make -j"$jobs"
make install
"$prefix/bin/php" -r 'exit(PHP_VERSION === "8.4.0" ? 0 : 1);'
