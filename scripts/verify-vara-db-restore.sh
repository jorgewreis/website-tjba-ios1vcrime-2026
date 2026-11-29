#!/usr/bin/env bash
# Só executa no VPS de origem, com o dump privado. Nenhuma conexão com a instância ativa.
set -euo pipefail
umask 077
fail() { printf 'RESTORE NÃO CONFIRMADO. Código: %s\n' "$1" >&2; exit 1; }
[[ $# == 5 && $EUID != 0 ]] || fail ARGUMENTOS
id=$1; sha=$2; schema=$3; expected=$4; expected_version=$5
[[ "$id" =~ ^vara-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$ && "$sha" =~ ^[a-f0-9]{64}$     && "$schema" =~ ^[a-zA-Z0-9_][a-zA-Z0-9_-]*$ && ${#schema} -le 64 ]] || fail ARGUMENTOS
[[ "$expected" =~ ^[0-9]+(:[0-9]+){4}$ ]] || fail INVENTARIO_ESPERADO
[[ "$expected_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+([+-][A-Za-z0-9._-]+)?$ ]] || fail VERSAO_ESPERADA
[[ "${schema,,}" != mysql && "${schema,,}" != information_schema && "${schema,,}" != performance_schema     && "${schema,,}" != sys && "${schema,,}" != test ]] || fail SCHEMA_RESERVADO
backup_dir="${HOME:?}/.vara-db-backups"
backup="$backup_dir/$id.sql.gz"
[[ -d "$backup_dir" && ! -L "$backup_dir" && -O "$backup_dir" && $(stat -c %a -- "$backup_dir") == 700     && -f "$backup" && ! -L "$backup" && -O "$backup" && $(stat -c %a -- "$backup") == 600 ]] || fail BACKUP_PRIVADO
actual=$(sha256sum -- "$backup")
[[ "${actual%% *}" == "$sha" ]] || fail HASH
for dep in mysql mysqld gzip timeout getconf; do
    command -v "$dep" >/dev/null || { printf 'Dependência ausente: %s\n' "$dep" >&2; fail DEPENDENCIA; }
done
mysql_server_version=$(mysqld --no-defaults --version 2>/dev/null) || fail VERSAO_MYSQL
isolated_version=$(sed -nE 's/.*mysqld[[:space:]]+Ver[[:space:]]+([0-9]+\.[0-9]+\.[0-9]+).*/\1/p' <<< "$mysql_server_version")
[[ -n "$isolated_version" && "$isolated_version" == "$expected_version" ]] || fail VERSAO_MYSQL_DIVERGENTE
# Recuse a validação se o host compartilhado já estiver sob pressão de CPU.
load_one=$(awk '{print $1}' /proc/loadavg)
cpu_count=$(getconf _NPROCESSORS_ONLN)
[[ "$cpu_count" =~ ^[1-9][0-9]*$ ]] || fail CARGA
awk -v load_avg="$load_one" -v cpus="$cpu_count" 'BEGIN { exit !(load_avg < cpus) }' || fail CARGA
# Use uma área de trabalho com pelo menos 2 GiB livres além de três vezes o dump
# descomprimido. Não guarde uma cópia SQL em disco para medir o tamanho.
available=$(df -Pk /tmp | awk 'END{print $4}')
[[ "$available" =~ ^[0-9]+$ && "$available" -ge 2097152 ]] || fail ESPACO
sqlbytes=$(timeout 120s bash -o pipefail -c 'gzip -dc -- "$1" 2>/dev/null | wc -c' _ "$backup") || fail GZIP
[[ "$sqlbytes" =~ ^[0-9]+$ && "$available" -ge $((2097152 + 3*(sqlbytes/1024+1))) ]] || fail ESPACO
area=$(mktemp -d /tmp/vara-restore.XXXXXXXX)
pid=''
cleanup() {
    if [[ -n "$pid" ]]; then
        kill -TERM "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true
    fi
    rm -rf -- "$area"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

# Socket exclusivo dentro de diretório 0700; jamais usa porta/TCP, arquivos de configuração
# do servidor ou usuário de produção. O agendador não executa eventos do dump.
socket="$area/m.sock"
unset MYSQL_PWD MYSQL_HOST MYSQL_TCP_PORT MYSQL_UNIX_PORT
mkdir -m 700 "$area/db"
timeout 120s mysqld --no-defaults --initialize-insecure --datadir="$area/db" --user="$(id -un)" \
    --log-error="$area/initialize.log" >"$area/install.log" 2>&1 || fail INIT
mysqld --no-defaults --datadir="$area/db" --user="$(id -un)" --socket="$socket" --pid-file="$area/m.pid" \
    --skip-networking --skip-log-bin --event-scheduler=DISABLED --mysqlx=0 --tmpdir="$area" \
    --innodb-buffer-pool-size=64M --max-connections=6 --log-error="$area/server.log" &
pid=$!
client=(mysql --no-defaults --no-login-paths --protocol=SOCKET --socket="$socket" --user=root --connect-timeout=2 --batch --skip-column-names)
ready=false
for ((i=0; i<40; i++)); do
    kill -0 "$pid" 2>/dev/null || fail INICIO
    if [[ -S "$socket" ]] && "${client[@]}" -e 'SELECT 1' >/dev/null 2>&1; then ready=true; break; fi
    sleep 1
done
[[ "$ready" == true && $(cat "$area/m.pid" 2>/dev/null) == "$pid" ]] || fail SOCKET
isolated=$("${client[@]}" -e 'SELECT @@skip_networking, @@event_scheduler, @@datadir' 2>"$area/check.log") || fail ISOLAMENTO
[[ "$isolated" == $'1\tDISABLED\t'"$area/db/" ]] || fail ISOLAMENTO
"${client[@]}" -e "CREATE DATABASE \`$schema\`" >"$area/create.log" 2>&1 || fail SCHEMA
# O cliente não usa --force: qualquer erro SQL impede o selo de restauração.
if ! gzip -dc -- "$backup" 2>"$area/gzip.log" | timeout 900s "${client[@]}" --binary-mode --database="$schema" >"$area/import.log" 2>&1; then
    fail IMPORTACAO
fi
# O dump de um schema não contém as contas globais mysql.user. Recrie, só no
# servidor descartável e com credenciais aleatórias, definidores dos objetos
# importados; limite-os ao schema sob teste e descarte todo o servidor no fim.
"${client[@]}" --raw --database="$schema" -e "
    SELECT DISTINCT CONCAT('CREATE USER IF NOT EXISTS ', QUOTE(SUBSTRING_INDEX(definer, '@', 1)), '@',
        QUOTE(SUBSTRING_INDEX(definer, '@', -1)), ' IDENTIFIED BY RANDOM PASSWORD;')
    FROM (
        SELECT DEFINER AS definer FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()
        UNION ALL SELECT DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
        UNION ALL SELECT DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
        UNION ALL SELECT DEFINER FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()
    ) definers
" >"$area/create-definers.sql" 2>"$area/definer-metadata.log" || fail METADADOS_DEFINERS
"${client[@]}" --raw --database="$schema" -e "
    SELECT DISTINCT CONCAT('GRANT SELECT, EXECUTE ON ', CHAR(96),
        REPLACE(definer_schema, CHAR(96), CONCAT(CHAR(96), CHAR(96))), CHAR(96), '.* TO ',
        QUOTE(SUBSTRING_INDEX(definer, '@', 1)), '@', QUOTE(SUBSTRING_INDEX(definer, '@', -1)), ';')
    FROM (
        SELECT TABLE_SCHEMA AS definer_schema, DEFINER AS definer FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE()
        UNION ALL SELECT ROUTINE_SCHEMA, DEFINER FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
        UNION ALL SELECT TRIGGER_SCHEMA, DEFINER FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
        UNION ALL SELECT EVENT_SCHEMA, DEFINER FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE()
    ) definers
" >"$area/grant-definers.sql" 2>"$area/definer-grant-metadata.log" || fail METADADOS_DEFINERS
if [[ -s "$area/create-definers.sql" ]]; then
    "${client[@]}" --binary-mode <"$area/create-definers.sql" >/dev/null 2>"$area/create-definers.log" || fail DEFINERS
fi
if [[ -s "$area/grant-definers.sql" ]]; then
    "${client[@]}" --binary-mode <"$area/grant-definers.sql" >/dev/null 2>"$area/grant-definers.log" || fail PRIVILEGIOS_DEFINERS
fi
inventory=$("${client[@]}" --database="$schema" -e "
    SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE';
    SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='VIEW';
    SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE();
    SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE();
    SELECT COUNT(*) FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE();
    SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'
       AND TABLE_NAME IN ('processos','cartas_expedidas','cartas_expedidas_subtarefas');" 2>"$area/inventory.log") || fail INVENTARIO
mapfile -t n <<< "$inventory"
[[ ${#n[@]} == 6 && ${n[0]} =~ ^[0-9]+$ && ${n[1]} =~ ^[0-9]+$ && ${n[2]} =~ ^[0-9]+$     && ${n[3]} =~ ^[0-9]+$ && ${n[4]} =~ ^[0-9]+$ && ${n[5]} == 3 ]] || fail INVENTARIO
[[ "${n[0]}:${n[1]}:${n[2]}:${n[3]}:${n[4]}" == "$expected" ]] || fail INVENTARIO_DIVERGENTE
# Homologue a migração e sua reaplicação no schema restaurado e na versão exata.
migration_file="$(dirname "$0")/processo-djen-vinculo.sql"
[[ -f "$migration_file" && ! -L "$migration_file" ]] || fail MIGRATION_AUSENTE
timeout 60s "${client[@]}" --database="$schema" <"$migration_file" >"$area/migration-first.log" 2>&1 || fail MIGRATION
timeout 60s "${client[@]}" --database="$schema" <"$migration_file" >"$area/migration-repeat.log" 2>&1 || fail MIGRATION_REAPLICACAO
enum_type=$("${client[@]}" --database="$schema" -e "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processos' AND COLUMN_NAME='classe_origem'" 2>"$area/migration-check.log") || fail MIGRATION_SCHEMA
[[ "$enum_type" == "enum('manual','datajud','djen')" ]] || fail MIGRATION_SCHEMA
link_table=$("${client[@]}" --database="$schema" -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='processo_djen_vinculos' AND TABLE_TYPE='BASE TABLE' AND ENGINE='InnoDB'" 2>>"$area/migration-check.log") || fail MIGRATION_SCHEMA
[[ "$link_table" == 1 ]] || fail MIGRATION_SCHEMA
# Cada view precisa aceitar preparação/execução sem ler registros. Se faltarem
# os definidores na instância de teste, registrar a falha e não declarar sucesso.
"${client[@]}" --raw --database="$schema" -e "
    SELECT CONCAT('SELECT 1 FROM ', CHAR(96), REPLACE(TABLE_NAME, CHAR(96), REPEAT(CHAR(96), 2)), CHAR(96), ' LIMIT 0;')
    FROM information_schema.VIEWS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME
" >"$area/check-views.sql" 2>"$area/metadata.log" || fail METADADOS_VIEWS
"${client[@]}" --binary-mode --database="$schema" <"$area/check-views.sql" >/dev/null 2>"$area/views.log" || fail LEITURA_VIEWS
"${client[@]}" --database="$schema" -e '
    SELECT COUNT(*) FROM processos; SELECT COUNT(*) FROM cartas_expedidas;
    SELECT COUNT(*) FROM cartas_expedidas_subtarefas;
' >/dev/null 2>"$area/read.log" || fail LEITURA
printf 'RESTORE ISOLADO OK %s sha256=%s database_version=%s tabelas=%s views=%s gatilhos=%s rotinas=%s eventos=%s migration_djen=aplicada_e_reaplicada\n' \
    "$id" "$sha" "$isolated_version" "${n[0]}" "${n[1]}" "${n[2]}" "${n[3]}" "${n[4]}"
