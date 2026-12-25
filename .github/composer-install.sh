#!/usr/bin/env bash
# GitHub sometimes answers a package download with 429 for a minute or so, and Composer retries a
# 429 only if it comes with a usable Retry-After. Another attempt takes the packages that were
# already downloaded from Composer's cache.
set -u

for wait in 20 60 120; do
  composer install --no-interaction --no-progress && exit 0
  echo "::warning::composer install failed. Trying again in ${wait} s."
  sleep "$wait"
done
composer install --no-interaction --no-progress
