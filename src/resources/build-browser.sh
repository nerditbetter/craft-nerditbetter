#!/bin/sh
# Run with: sh src/resources/build-browser.sh
set -eu
cd "$(dirname "$0")"
npm exec --yes --package=esbuild@0.25.12 -- esbuild nerditbetter.js \
  --minify --target=es2019 --legal-comments=inline --outfile=publish/nerditbetter.js
