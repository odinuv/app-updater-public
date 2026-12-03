#!/usr/bin/env bash
# Decrypt a downloaded CI artifact (needs ARTIFACT_KEY).
# Usage: decrypt-artifact.sh <zip-or-file> <dest-dir>
set -Eeuo pipefail

input="${1:?zip or file required}"
dest="${2:?dest dir required}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [[ "$input" == *.zip ]]; then
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' EXIT
  unzip -q "$input" -d "$tmp"
  shopt -s nullglob
  files=("$tmp"/*)
  if [[ ${#files[@]} -ne 1 ]]; then
    echo "Expected exactly one file in $input, found ${#files[@]}" >&2
    exit 1
  fi
  input="${files[0]}"
fi

"$here/ci/artifact.sh" decrypt "$input" "$dest"
