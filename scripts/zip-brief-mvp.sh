#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist
(
  cd wordpress
  zip -q -FS ../dist/kompasz-brief.zip kompasz-brief/*.php kompasz-brief/assets/brief.{css,js}
)
unzip -t dist/kompasz-brief.zip
