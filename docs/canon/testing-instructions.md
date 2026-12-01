---
id: testing-instructions
title: "Instruções de Testes e QA"
version: "1.0"
date: "2026-02-21"
---

# Testes e QA (instruções rápidas)

Passos para testes manuais (smoke tests) no ambiente dev:

1. Verificar deploy recente em dev.ios1vcrime.com.br.  
2. Login com usuário de teste (admin) e validar fluxo de autenticação.  
3. Navegar para módulos principais: Guias, Usuários, Audiências, Cartório e Gabinete.  
4. Validar sessão autenticada via endpoint auxiliar legado ainda ativo: `GET /admin/api/checkToken.php`.  
5. Testar pelo menos um endpoint oficial em `public/api/` consumido pela interface real do módulo alterado. Exemplos: `/api/cartorio-guias/list.php`, `/api/sala-audiencias-pauta/occupied-slots.php`, `/api/processos/classe-read.php?numero=...`.  
6. Quando houver mudança administrativa, validar também endpoints oficiais de `public/api/admin/`, como `/api/admin/feriados/list.php`.  
7. Os endpoints legados da raiz `api/documents.php`, `api/guia.php`, `api/guia_pdf.php`, `api/notifications.php` e `api/users.php` foram removidos. O smoke test canônico permanece em `public/api/`. A árvore `api/mni3/` continua fora desse recorte.  

Testes automatizados (sugestão):

- PHP Unit: escrever testes para serviços em `app/services/` (PHPUnit).  
- PHPStan: análise estática para `app/` (nível 7 recomendado).  
- lint CSS/JS: usar stylelint / ESLint conforme necessidade.

## Sandbox isolado de autenticação

O procedimento canônico e as evidências REI-93 estão em
`docs/90-releases/rei-93-auth-sandbox-evidence.md`. A preparação baixa apenas
dependências fixadas e o runner cria e remove o sandbox a cada execução:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File tests/auth/prepare-dependencies.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File tests/auth/run-isolated-auth-e2e.ps1
```

`bootstrap.ps1` e `run-auth-tests.ps1` permanecem aliases compatíveis do
runner. Em interrupção externa, `cleanup.ps1` recupera somente recursos com o
rótulo validado do sandbox; não use os entrypoints legados individuais nem o
Compose histórico. A preparação precisa de egress para o repositório Composer;
os contêineres de teste não têm egress.

Mesmo após validação futura do fluxo HTTP local, evidência de cookies `Secure`
em HTTPS, comportamento em iframe e paridade com produção exige testes próprios.

Relatar falhas em issue com passos para reproduzir, logs e URL do ambiente dev.

