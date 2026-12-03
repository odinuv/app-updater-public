#!/usr/bin/env bash
# AES-256 encrypt/decrypt of a directory (public repo: never upload logs in the clear).
# Usage: artifact.sh encrypt <src> <out> | decrypt <in> <dest>
set -Eeuo pipefail

mode="${1:-}"

case "$mode" in
  encrypt)
    src="${2:?src dir required}"
    out="${3:?out file required}"
    : "${ARTIFACT_KEY:?ARTIFACT_KEY is required}"
    tar -C "$src" -czf - . | openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:ARTIFACT_KEY -out "$out"
    ;;
  decrypt)
    in="${2:?in file required}"
    dest="${3:?dest dir required}"
    : "${ARTIFACT_KEY:?ARTIFACT_KEY is required}"
    if [[ ! -f "$in" ]]; then
      echo "WARNING: $in not found; nothing to decrypt"
      exit 0
    fi
    mkdir -p "$dest"
    openssl enc -d -aes-256-cbc -pbkdf2 -pass env:ARTIFACT_KEY -in "$in" | tar -C "$dest" -xzf -
    ;;
  *)
    echo "Usage: artifact.sh encrypt <src-dir> <out-file> | decrypt <in-file> <dest-dir>" >&2
    exit 2
    ;;
esac
