#!/usr/bin/env bash
set -euo pipefail

# Containers we expect to carry the shared secret env var
containers=("arkon_oauth")

# If you later add another container that needs the secret, append it here:
# containers+=("another_service_name")

missing=0
declare -A secrets
echo "🔐 TOKEN_SERVICE_SHARED_SECRET check"
echo "-----------------------------------"
for c in "${containers[@]}"; do
  if ! docker ps --format '{{.Names}}' | grep -qx "$c"; then
    echo "⚠️  $c: not running"
    missing=$((missing+1))
    continue
  fi
  val="$(docker exec -it "$c" printenv TOKEN_SERVICE_SHARED_SECRET 2>/dev/null | tr -d '\r\n' || true)"
  if [[ -z "${val:-}" ]]; then
    echo "❌ $c: TOKEN_SERVICE_SHARED_SECRET is empty or not set"
    continue
  fi
  secrets["$c"]="$val"
  short="${val:0:6}…${val: -6}"
  sha="$(printf '%s' "$val" | sha256sum | cut -d' ' -f1)"
  echo "✅ $c: $short   (sha256: $sha)"
done

# Compare all non-empty values
uniq_count="$(printf '%s\n' "${secrets[@]}" | sort | uniq | wc -l | tr -d ' ')"
if [[ "${#secrets[@]}" -gt 1 && "$uniq_count" -ne 1 ]]; then
  echo "❌ MISMATCH: secrets differ across containers"
  exit 2
fi

if [[ "$missing" -gt 0 ]]; then
  echo "⚠️  Note: $missing container(s) missing; comparison limited."
fi

echo "✅ Secrets consistent."
