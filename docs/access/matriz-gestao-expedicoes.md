# Matriz — Gestão de Expedições

Páginas em `GestaoExpedicoesPages`. A regra fica em `PageAccessRegistry`.

| Página | Regra | Quem acessa |
|---|---|---|
| `gestaoexpedicoes`, `gestaoexpedicoescreate`, `gestaoexpedicoesdetalhe` | `areas_a` Cartório ou Gabinete | `ESTAGIARIO`/`SERVIDOR` de Cartório ou Gabinete. `ADMIN` e `CHEFIA` (inclui `DIRETORA` e `MAGISTRADA`) entram pelo bypass interno. Audiências, estudante e consultor não entram. |
| `gestaoexpedicoesverbos`, `gestaoexpedicoestipos`, `gestaoexpedicoesdestinos`, `gestaoexpedicoesmeios`, `gestaoexpedicoesregras`, `gestaoexpedicoesregrasetapas` | `gestao` | Somente `ADMIN` e `CHEFIA`. Perfil operacional não administra catálogos nem regras. |
