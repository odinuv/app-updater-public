#!/usr/bin/env bash
# Restore state (fix-memory, run-history) from the latest completed run that has it.
# Exit 0: restored or genuinely nothing to restore. Any other failure exits non-zero: starting fresh
# on an API error would overwrite state.
# Usage: restore-state.sh <workflow-file> <dest-dir>
set -Eeuo pipefail

workflow="${1:?workflow file required}"
dest="${2:?dest dir required}"

mkdir -p "$dest"

if ! run_ids="$(gh run list --workflow "$workflow" --status completed --limit 20 --json databaseId -q '.[].databaseId')"; then
  echo "ERROR: listing previous runs failed; not starting fresh" >&2
  exit 1
fi

# download <run-id> <artifact> <dir>: 0 ok, 2 no such artifact, 1 error.
download() {
  local err
  if err="$(gh run download "$1" -n "$2" -D "$3" 2>&1)"; then
    return 0
  fi
  if grep -qiE 'no (valid )?artifacts? (found|matches)' <<<"$err"; then
    return 2
  fi
  echo "ERROR: downloading '$2' from run $1 failed: $err" >&2
  return 1
}

for id in $run_ids; do
  rc=0; download "$id" fix-memory "$dest/fix-memory" || rc=$?
  case "$rc" in
    0)
      rc=0; download "$id" run-history "$dest/run-history" || rc=$?
      case "$rc" in
        0) ;;
        2) echo "WARNING: run $id has fix-memory but no run-history" ;;
        *) exit 1 ;;
      esac
      echo "Restored state from run $id"
      exit 0
      ;;
    2) continue ;;
    *) exit 1 ;;
  esac
done

echo "No previous run with state artifacts found; starting fresh"
exit 0
