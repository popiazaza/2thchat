#!/bin/sh
# Rebuilds the minified files the templates load. Needs Node.js (npx downloads the pinned tools).
set -e
cd "$(dirname "$0")/../th_chat"
npx -y terser@5.36.0 static/js/th_chat.js -c -m -o static/js/th_chat.min.js
npx -y csso-cli@4.0.2 static/css/th_chat.css -o static/css/th_chat.min.css
echo "built static/js/th_chat.min.js and static/css/th_chat.min.css"
