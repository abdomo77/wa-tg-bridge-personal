#!/bin/sh
set -eu
umask 077
rmdir /tmp/slack-login 2>/dev/null || true
rm -f /login/viewer.sock
Xvfb :99 -screen 0 1366x850x24 -nolisten tcp &
sleep 1
exec node server.mjs
