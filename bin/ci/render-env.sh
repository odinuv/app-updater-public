#!/usr/bin/env bash
# Render <unit-dir>/.env.local: from the unit's Terraform provisioning, then TARGET_<UNIT>__<VAR> secrets.
# Never fails or prints secret values.
# Usage: render-env.sh <unit-dir> <slug>
# Env:   TF_STATE_BUCKET, AWS_*, ALL_SECRETS_JSON, TERRAFORM_BIN (optional)
set -Eeuo pipefail

UNIT_DIR="$(cd "${1:?unit dir required}" && pwd)"
SLUG="${2:?slug required}"
TERRAFORM_BIN="${TERRAFORM_BIN:-terraform}"
ENV_FILE="$UNIT_DIR/.env.local"

prefix="TARGET_$(echo "$SLUG" | tr 'a-z.-' 'A-Z__')__"

# "$" escaped after @json: dotenv interpolates it in double quotes.
manual="$(jq -r --arg p "$prefix" \
  'to_entries[] | select(.key | startswith($p)) | "\(.key | ltrimstr($p))=\(.value | @json | gsub("\\$"; "\\$"))"' \
  <<<"${ALL_SECRETS_JSON:-{\}}" || true)"

# Target code (update-env.sh, Terraform) must not see every repo secret.
unset ALL_SECRETS_JSON

# Pipeline steps commit untracked files: exclude .env.local via info/exclude in case the target's .gitignore misses it.
exclude_env_local() {
  local exclude
  exclude="$(git -C "$UNIT_DIR" rev-parse --git-path info/exclude 2>/dev/null)" || return 0
  if [[ "$exclude" != /* && ! "$exclude" =~ ^[A-Za-z]: ]]; then
    exclude="$UNIT_DIR/$exclude"
  fi
  mkdir -p "$(dirname "$exclude")"
  if ! grep -qxF '.env.local' "$exclude" 2>/dev/null; then
    if [[ -s "$exclude" && -n "$(tail -c1 "$exclude")" ]]; then
      echo >> "$exclude"
    fi
    echo '.env.local' >> "$exclude"
  fi
}
exclude_env_local

render_from_terraform() {
  local ci_dir="$UNIT_DIR/provisioning/ci"
  local platform=aws

  (cd "$ci_dir" && "$TERRAFORM_BIN" init -input=false -reconfigure \
    -backend-config=./s3.tfbackend \
    -backend-config="bucket=${TF_STATE_BUCKET:-}" \
    -backend-config="key=${SLUG}.tfstate" \
    -backend-config="dynamodb_table=") || return 1

  if grep -Eq '\bgcp\b' "$ci_dir/update-env.sh"; then
    platform=gcp
  fi

  (cd "$UNIT_DIR" && ./provisioning/ci/update-env.sh -e .env.local -a "$platform")
}

if [[ -f "$UNIT_DIR/provisioning/ci/update-env.sh" ]]; then
  if ! render_from_terraform; then
    echo "WARNING: rendering env from Terraform provisioning failed for '$SLUG'; continuing"
  fi
else
  echo "No provisioning/ci/update-env.sh for '$SLUG'; skipping Terraform env rendering"
fi

if [[ -n "$manual" ]]; then
  if [[ -s "$ENV_FILE" && -n "$(tail -c1 "$ENV_FILE")" ]]; then
    echo >> "$ENV_FILE"
  fi
  printf '%s\n' "$manual" >> "$ENV_FILE"
  echo "Appended $(printf '%s\n' "$manual" | wc -l | tr -d ' ') manual secret(s) for '$SLUG'"
fi

exit 0
