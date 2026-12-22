#!/usr/bin/env bash

set -e
set -o pipefail

# Root directory
cd $( dirname "${BASH_SOURCE[0]}" )/..

# Trust the CA used by the running pebble server
tempfile=$(mktemp)
trap "{ rm -f $tempfile; }" EXIT
docker cp acme_pebble:/test/certs/pebble.minica.pem "$tempfile"

php -d openssl.cafile="$tempfile" -d curl.cainfo="$tempfile" ./vendor/bin/simple-phpunit "$@"
