#!/usr/bin/env bash
set -euo pipefail

for name in DEPLOY_USER DEPLOY_HOST BACKUP_ID BACKUP_SHA256 RESTORE_SCHEMA RESTORE_INVENTORY RESTORE_DATABASE_VERSION VALIDATE_DJEN_MIGRATION GITHUB_RUN_ID GITHUB_RUN_ATTEMPT; do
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
[[ "$RESTORE_DATABASE_VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([+-][A-Za-z0-9._-]+)?$ ]] || {
  echo 'Versão exata do banco ausente ou inválida; restauração não confirmada.' >&2
  exit 1
}
[[ "$VALIDATE_DJEN_MIGRATION" == true || "$VALIDATE_DJEN_MIGRATION" == false ]] || {
  echo 'Opção de homologação DJEN inválida; restauração não confirmada.' >&2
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
if [[ "$VALIDATE_DJEN_MIGRATION" == true ]]; then
  scp "${ssh_args[@]}" scripts/migrate-processo-djen-vinculo.php "${remote}:${remote_stage}/migrate-processo-djen-vinculo.php"
fi

ssh "${ssh_args[@]}" "$remote" bash -s -- \
  "$remote_stage" "$BACKUP_ID" "$BACKUP_SHA256" "$RESTORE_SCHEMA" "$RESTORE_INVENTORY" "$RESTORE_DATABASE_VERSION" "$VALIDATE_DJEN_MIGRATION" <<'REMOTE'
set -euo pipefail
stage=$1; id=$2; sha=$3; schema=$4; inventory=$5; database_version=$6; validate_djen=$7
if [[ $(id -u) == 0 ]]; then
  command -v runuser >/dev/null || { echo 'RESTORE NÃO CONFIRMADO. Código: RUNUSER' >&2; exit 1; }
  id nobody >/dev/null 2>&1 || { echo 'RESTORE NÃO CONFIRMADO. Código: USUARIO_ISOLADO' >&2; exit 1; }
  group=$(id -gn nobody)
  worker_home=$(mktemp -d /tmp/vara-restore-worker.XXXXXXXX)
  cleanup_worker() { rm -rf -- "$worker_home"; }
  trap cleanup_worker EXIT
  chown nobody:"$group" "$worker_home"
  chmod 700 "$worker_home"
  install -d -o nobody -g "$group" -m 700 "$worker_home/.vara-db-backups"
  install -o nobody -g "$group" -m 600 "$HOME/.vara-db-backups/$id.sql.gz" \
    "$worker_home/.vara-db-backups/$id.sql.gz"
  install -o nobody -g "$group" -m 700 "$stage/verify-restore.sh" \
    "$worker_home/verify-restore.sh"
  if [[ "$validate_djen" == true ]]; then
    install -o nobody -g "$group" -m 600 "$stage/migrate-processo-djen-vinculo.php" \
      "$worker_home/migrate-processo-djen-vinculo.php"
  fi
  runuser -u nobody -- env HOME="$worker_home" PATH="$PATH" bash "$worker_home/verify-restore.sh" \
    "$id" "$sha" "$schema" "$inventory" "$database_version" "$validate_djen"
else
  bash "$stage/verify-restore.sh" "$id" "$sha" "$schema" "$inventory" "$database_version" "$validate_djen"
fi
REMOTE
