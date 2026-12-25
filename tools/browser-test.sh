#!/bin/sh
# Runs tests/browser.js (the chat page in a browser, on a test forum). Needs Node.js and Google
# Chrome; npm installs the pinned playwright-core (no browser download) into a folder of its own
# the first time. See tests/browser.js for the settings it reads.
set -e
DIR="${THCHAT_PLAYWRIGHT_DIR:-${TMPDIR:-/tmp}/thchat-playwright-1.49.1}"
if [ ! -d "$DIR/node_modules/playwright-core" ]; then
  npm install --prefix "$DIR" --no-save --no-audit --no-fund --silent playwright-core@1.49.1
fi
NODE_PATH="$DIR/node_modules" node "$(dirname "$0")/../tests/browser.js" "$@"
