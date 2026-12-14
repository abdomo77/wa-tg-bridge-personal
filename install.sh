#!/usr/bin/env bash
# Download a fresh copy only on first use. Subsequent runs use the same local files.
set -euo pipefail
umask 077
dir="$HOME/personal-bridge"
if ! docker info >/dev/null 2>&1 || ! docker compose version >/dev/null 2>&1; then
    echo 'Docker with Compose must be running • تأكد من تشغيل Docker مع Compose' >&2
    exit 1
fi
if [[ ! -d "$dir" ]]; then
    tmp=$(mktemp -d "$HOME/.personal-bridge.XXXXXXXX")
    trap 'rm -r -- "$tmp"' EXIT
    curl -fsSL --retry 3 https://codeload.github.com/abdomo77/wa-tg-bridge-personal/tar.gz/refs/heads/personal -o "$tmp/source.tar.gz"
    mkdir "$tmp/app"
    tar -xzf "$tmp/source.tar.gz" --strip-components=1 -C "$tmp/app"
    test -f "$tmp/app/start.sh"
    mv "$tmp/app" "$dir"
fi
if [[ ! -f "$dir/start.sh" || ! -f "$dir/runtime/Dockerfile" ]]; then
    echo "Existing folder $dir is not a Personal Bridge installation. No files were changed." >&2
    exit 1
fi
bash "$dir/start.sh"
