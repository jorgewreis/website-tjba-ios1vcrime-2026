#!/usr/bin/env bash
set -euo pipefail

for name in DEPLOY_USER DEPLOY_HOST BACKUP_ID BACKUP_SHA256 RESTORE_SCHEMA RESTORE_INVENTORY GITHUB_RUN_ID GITHUB_RUN_ATTEMPT; do
  if [[ -z "${!name:-}" ]]; then
    echo "::error::Variável obrigatória ausente: ${name}"
    exit 1
  fi
done

[[ "$GITHUB_RUN_ID" =~ ^[0-9]+$ && "$GITHUB_RUN_ATTEMPT" =~ ^[0-9]+$ ]] || {
  echo "::error::Identificador de execução inválido."
  exit 1
}
[[ "$BACKUP_ID" =~ ^vara-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$ ]] || {
  echo "::error::ID de backup inválido."
  exit 1
}
[[ "$BACKUP_SHA256" =~ ^[a-f0-9]{64}$ ]] || {
  echo "::error::SHA-256 de backup inválido."
  exit 1
}
[[ "$RESTORE_SCHEMA" =~ ^[a-zA-Z0-9_][a-zA-Z0-9_-]*$ && ${#RESTORE_SCHEMA} -le 64 ]] || {
  echo "::error::Nome temporário de schema inválido."
  exit 1
}
[[ "$RESTORE_INVENTORY" =~ ^[0-9]+(:[0-9]+){4}$ ]] || {
  echo "::error::Inventário de backup inválido."
  exit 1
}

remote="${DEPLOY_USER}@${DEPLOY_HOST}"
remote_stage="/tmp/ios1vcrime-vara-restore-${GITHUB_RUN_ID}-${GITHUB_RUN_ATTEMPT}"
ssh_args=(-i "$HOME/.ssh/id_ed25519" -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes)
cleanup() {
  ssh "${ssh_args[@]}" "$remote" "rm -rf -- '$remote_stage'" >/dev/null 2>&1 || true
}

ssh "${ssh_args[@]}" "$remote" "umask 077 && mkdir -- '$remote_stage'"
trap cleanup EXIT
scp "${ssh_args[@]}" scripts/verify-vara-db-restore.sh "${remote}:${remote_stage}/verify-restore.sh"

printf -v script_q '%q' "$remote_stage/verify-restore.sh"
printf -v backup_id_q '%q' "$BACKUP_ID"
printf -v backup_sha_q '%q' "$BACKUP_SHA256"
printf -v schema_q '%q' "$RESTORE_SCHEMA"
printf -v inventory_q '%q' "$RESTORE_INVENTORY"
ssh "${ssh_args[@]}" "$remote" \
  "bash ${script_q} ${backup_id_q} ${backup_sha_q} ${schema_q} ${inventory_q}"
