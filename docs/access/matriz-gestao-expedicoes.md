# Matriz — Gestão de Expedições

Páginas em `GestaoExpedicoesPages`. A regra fica em `PageAccessRegistry`.

| Página | Regra | Quem acessa |
|---|---|---|
| `gestaoexpedicoes`, `gestaoexpedicoescreate`, `gestaoexpedicoesdetalhe` | `areas_a` Cartório ou Gabinete | `ESTAGIARIO`/`SERVIDOR` de Cartório ou Gabinete. `ADMIN` e `CHEFIA` (inclui `DIRETORA` e `MAGISTRADA`) entram pelo bypass interno. Audiências, estudante e consultor não entram. |
| `gestaoexpedicoesverbos`, `gestaoexpedicoescategorias`, `gestaoexpedicoestipos`, `gestaoexpedicoesdestinos`, `gestaoexpedicoesmeios`, `gestaoexpedicoesregras`, `gestaoexpedicoesregrasetapas` | `gestao` | Somente `ADMIN` e `CHEFIA`. Perfil operacional não administra catálogos nem regras. |

**Menu lateral global (`home.php`):** apenas `Expedições` (sem ícone) e `Regras de tarefas` (sem ícone, `ADMIN`/`CHEFIA`).

**Subnav do módulo (`gestao-expedicoes-shell.php`):** perfis `ADMIN`/`CHEFIA` veem catálogos administrativos (Ações, Tipos, Documentos, Destinos, Sistemas, Regras, Etapas) além das páginas operacionais. Rotas e APIs inalteradas.

Acesso à página não autoriza o processo. Leitura e mutação de expedição ou tarefa usam `GestaoExpedicoesRecordAccess`: a lotação do processo (`ProcessoSetorAuthorization`) continua obrigatória, inclusive para perfil elevado e para processo sigiloso. Consultar a expedição mostra as tarefas das duas áreas. Executar tarefa exige a área da tarefa (`cartorio` ou `gabinete`), salvo `ADMIN`/`CHEFIA` que já tenham acesso ao processo.
