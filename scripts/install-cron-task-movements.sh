#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PHP_BIN="$(command -v php)"
MARKER='# ios1vcrime-task-movements-retention'
command -v crontab >/dev/null
mkdir -p "$ROOT/storage/logs"
current="$(mktemp)"
stderr_file="$(mktemp)"
new_file="$(mktemp)"
trap 'rm -f "$current" "$stderr_file" "$new_file"' EXIT

if LC_ALL=C crontab -l >"$current" 2>"$stderr_file"; then
  :
else
  status=$?
  if [[ "$status" -eq 1 ]] && [[ ! -s "$current" ]] && [[ "$(wc -l < "$stderr_file")" -eq 1 ]] && grep -qxE 'no crontab for .+' "$stderr_file"; then
    :
  else
    cat "$stderr_file" >&2
    exit 1
  fi
fi

case "$ROOT$PHP_BIN" in
  *'%'*|*$'\n'*|*$'\r'*) echo 'Caminho incompatível com crontab.' >&2; exit 1 ;;
esac
quote_shell() { local escaped="${1//\'/\'\\\'\'}"; printf "'%s'" "$escaped"; }
root_quoted="$(quote_shell "$ROOT")"
php_quoted="$(quote_shell "$PHP_BIN")"
script_quoted="$(quote_shell "$ROOT/scripts/purge-task-movements.php")"
log_quoted="$(quote_shell "$ROOT/storage/logs/task-movements-retention.log")"
line="35 3 * * * cd $root_quoted && $php_quoted $script_quoted >> $log_quoted 2>&1 $MARKER"

awk -v marker="$MARKER" -v line="$line" '
  index($0, marker) {
    if (found++) { invalid = 1; exit 1 }
    print line
    next
  }
  { print }
  END { if (!found && !invalid) print line; if (invalid) exit 1 }
' "$current" >"$new_file" || { echo 'Marcador duplicado; crontab preservado.' >&2; exit 1; }

if ! cmp -s "$current" "$new_file"; then
  crontab "$new_file"
fi
