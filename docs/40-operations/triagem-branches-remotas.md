# Triagem das branches remotas fora da main

Registro da REI-358 em 01/12/2026, depois do fetch de `origin/main` `1df95ce8`.
Comparação: `git cherry origin/main <branch>` e `git diff --shortstat origin/main...<branch>`.
Nenhuma branch abaixo é ancestral da main. A ref só foi excluída quando não havia patch exclusivo.

Restaurar uma ref excluída: `git push origin <sha>:refs/heads/<nome>`.

## Já ausentes no remoto

Sumiram com o merge, antes desta triagem: `cursor/rei-361-version-bump` (PR 701), `cursor/rei-377-eslint-mortos` (PR 704) e `codex/dashboard2-complete-fix-20261130` (PR 689).

## Excluídas nesta triagem

| Branch | SHA | Motivo |
| --- | --- | --- |
| `codex/rei70-atual` | `a94e3b2f9344228b5582629d6341337016e4f8ed` | `git cherry` marcou os 2 commits como patch já presente na main (`+0`). |
| `codex/rei-157-runbook-isolado` | `d91549f22c3b841913d2ef346bf2147c24bf879c` | Diff a partir do merge-base vazio. |
| `codex/rei114-race-test-20261116` | `b56f438de775cb0c5ffec4f9082f783b022a879e` | Diff a partir do merge-base vazio. |
| `codex/rei157-current` | `aee9a1d1a96ce1ad5c0780fdcbe05d29999416d9` | Diff a partir do merge-base vazio. |

## Preservadas

Há patch que o `git cherry` não encontrou na main. Não reabro PR: a base está muito atrás e o trabalho associado já foi fechado sem merge ou entrou por outro commit. A ref fica até uma exclusão explícita.

| Branch | Commits à frente | Patches exclusivos | Diff exclusivo |
| --- | --- | --- | --- |
| `codex/cartas-recebidas-details-only` | 2 | 2 | 4 arquivos, +9/−6 |
| `codex/dev-rollback-rei78-20261117` | 3 | 2 | 6 arquivos, +204/−5 |
| `codex/fix-cartas-recebidas-fatal` | 2 | 2 | 4 arquivos, +10/−6 |
| `codex/rei-68-playwright-upload` | 9 | 8 | 35 arquivos, +2152/−16 |
| `codex/rei101-isolado` | 3 | 3 | 9 arquivos, +385/−35 |
| `codex/rei105-atomic-guia-20261117` | 12 | 10 | 3 arquivos, +10/−16 |
| `codex/rei114-calendar-atomic-20261116` | 26 | 23 | 4 arquivos, +15/−17 |
| `codex/rei114-calendar-current-20261116` | 4 | 4 | 13 arquivos, +612/−23 |
| `codex/rei114-preservar-feriados` | 3 | 3 | 4 arquivos, +39/−3 |
| `codex/rei115-atomic-conclusion-20261116` | 3 | 2 | 3 arquivos, +6/−1 |
| `codex/rei125-composer-platform-20261116` | 3 | 2 | 7 arquivos, +51/−10 |
| `codex/rei126-escolha-explicita` | 7 | 6 | 4 arquivos, +10/−13 |
| `codex/rei127-cache-toast` | 4 | 4 | 4 arquivos, +108/−4 |
| `codex/rei130-comarca` | 5 | 2 | 2 arquivos, +6/−5 |
| `codex/rei130-extra` | 6 | 4 | 12 arquivos, +239/−29 |
| `codex/rei152-create-mysql-qa-20261125` | 2 | 2 | 19 arquivos, +1945/−77 |
| `codex/rei152-linux-ci-20261125` | 6 | 5 | 19 arquivos, +2750/−202 |
| `codex/rei153-current` | 2 | 1 | 23 arquivos, +773/−102 |
| `codex/rei161-active-session-20261116` | 6 | 4 | 6 arquivos, +198/−9 |
| `codex/rei161-active-session-main-20261116` | 13 | 6 | 15 arquivos, +921/−37 |
| `codex/rei250-prep-20261122` | 4 | 2 | 27 arquivos, +2162/−98 |
| `codex/rei69-unit-access-20261116` | 27 | 20 | 17 arquivos, +1419/−35 |
| `codex/rei85-delete-no-global-sync-20261117` | 3 | 2 | 5 arquivos, +20/−6 |
| `codex/rei85-instituicao-atomic` | 10 | 8 | 3 arquivos, +11/−16 |
| `fix/footer-deployment-timestamp` | 2 | 2 | 6 arquivos, +64/−3 |
| `fix/footer-two-lines` | 2 | 2 | 4 arquivos, +10/−2 |
| `fix/top10-verification-portability-20261127` | 2 | 2 | 7 arquivos, +158/−10 |

`delete_branch_on_merge` permanece ligado. Esta triagem não abre PR de rebase e não altera produção.
