#!/bin/sh
# Only enable control of the dedicated browser during interactive sign-in.
set -eu
umask 077
mkdir /tmp/slack-login
rm -f /login/viewer.sock
trap 'kill "$vnc" "$proxy" 2>/dev/null || true; rm -f /login/viewer.sock; rmdir /tmp/slack-login' EXIT
x11vnc -display :99 -localhost -nopw -forever -rfbport 5900 -quiet -noxdamage &
vnc=$!
node login.mjs &
proxy=$!
timeout 1200 websockify --web=/usr/share/novnc 127.0.0.1:6081 127.0.0.1:5900
