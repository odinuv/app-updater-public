#!/usr/bin/env bash
# Applies the untrusted feedback patch to a checkout as data. The whole patch is refused (exit 1) on
# an absolute, `..`, `.git`, gitignored or quoted path (ignored paths hide from the guard), a
# symlink/submodule, rename/copy or binary change. Changes stay unstaged so the guard sees new files.
# Usage: feedback-apply.sh <checkout> <patch>   (empty patch: exit 0)
set -Eeuo pipefail

work="${1:?checkout required}"
patch="${2:?patch required}"
patch="$(cd "$(dirname "$patch")" && pwd)/$(basename "$patch")"

[[ -s "$patch" ]] || exit 0

g() { git -c core.hooksPath=/dev/null -c core.fsmonitor=false -c core.quotepath=true -C "$work" "$@"; }
reject() { echo "patch rejected: $1" >&2; exit 1; }

summary="$(g apply --summary "$patch" 2>/dev/null)" || reject "unparseable patch"
if grep -Eq 'mode (120000|160000) |=> (120000|160000) |mode change (120000|160000) =>|^ (rename|copy) ' <<<"$summary"; then
  reject "symlink, submodule, rename or copy"
fi

numstat="$(g apply --numstat "$patch" 2>/dev/null)" || reject "unparseable patch"
[[ -n "$numstat" ]] || exit 0
while IFS=$'\t' read -r added deleted path; do
  [[ "$added" != "-" && "$deleted" != "-" ]] || reject "binary change"
  lower="${path,,}"
  [[ -n "$path" ]] || reject "empty path"
  [[ "$path" != \"* ]] || reject "quoted path"
  [[ "$path" != *" => "* ]] || reject "rename"
  [[ "$path" != /* ]] || reject "absolute path"
  [[ "/$path/" != */../* ]] || reject "path with .."
  [[ "/$lower/" != */.git/* ]] || reject "path inside .git"
  rc=0
  g check-ignore --no-index -q -- "$path" || rc=$?
  case "$rc" in
    0) reject "gitignored path" ;;
    1) ;;
    *) reject "could not check ignore rules" ;;
  esac
done <<<"$numstat"

g apply --index --binary "$patch" 2>/dev/null || reject "patch does not apply"
g reset -q
