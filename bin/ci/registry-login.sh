#!/usr/bin/env bash
# Logs docker in to a target's private registry so its compose stack can pull images.
# Usage: registry-login.sh <slug>
# Reads REGISTRY_<UNIT>__URL / __USERNAME / __PASSWORD from ALL_SECRETS_JSON (<UNIT> as for
# render-env.sh). None set: nothing to do. A partial set fails, so a typo surfaces here rather than
# as an image-pull error deep in the run. Use a pull-only account: later steps run target code.
# An ECR URL (<account>.dkr.ecr.<region>.amazonaws.com) has no long-lived password: USERNAME and
# PASSWORD are then an IAM access key, exchanged here for ECR's 12-hour login.
set -Eeuo pipefail

slug="${1:?slug required}"
docker_bin="${DOCKER_BIN:-docker}"
aws_bin="${AWS_BIN:-aws}"
prefix="REGISTRY_$(tr 'a-z.-' 'A-Z__' <<<"$slug")__"
secrets="${ALL_SECRETS_JSON:-{\}}"

get() { jq -r --arg k "${prefix}$1" '.[$k] // empty' <<<"$secrets"; }
url="$(get URL)"; user="$(get USERNAME)"; pass="$(get PASSWORD)"

if [ -z "$url" ] && [ -z "$user" ] && [ -z "$pass" ]; then
  echo "No registry credentials for '$slug'"
  exit 0
fi
if [ -z "$url" ] || [ -z "$user" ] || [ -z "$pass" ]; then
  echo "ERROR: ${prefix}URL, ${prefix}USERNAME and ${prefix}PASSWORD must all be set" >&2
  exit 1
fi

if [[ "$url" =~ ^[0-9]{12}\.dkr\.ecr\.([a-z0-9-]+)\.amazonaws\.com$ ]]; then
  # The key only reaches the aws call, never the environment of later steps.
  pass="$(AWS_ACCESS_KEY_ID="$user" AWS_SECRET_ACCESS_KEY="$pass" \
    "$aws_bin" ecr get-login-password --region "${BASH_REMATCH[1]}")"
  user=AWS
fi

printf '%s' "$pass" | "$docker_bin" login "$url" -u "$user" --password-stdin
echo "$url" > "${REGISTRY_LOGIN_RECORD:-/dev/null}"
echo "Logged in to $url"
