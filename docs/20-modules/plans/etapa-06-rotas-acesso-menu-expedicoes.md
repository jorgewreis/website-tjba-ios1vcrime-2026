# Plano de Implementação — Etapa 06: Rotas, acesso e menu lateral (REI-448 a REI-457)

**Issue de etapa:** REI-388
**Escopo:** Adicionar rotas, políticas de acesso, proteção de APIs e integração ao menu lateral para o módulo de Gestão de Expedições (protótipo interno).

## Premissas e restrições
- Protótipo interno, dados sintéticos.
- Seguir padrões existentes de rotas em `public/frame.php` e `public/api/`.
- Usar `ApiAccessGuard` e `AccessEvaluator` para autorização.
- Menu lateral em `app/views/internal/menu/` ou `public/frame.php`.
- CSRF via token existente.
- Validação por registro para APIs operacionais.
- Não modificar código de FokusCloud.
- Testes sintéticos e lint antes de PR.
- Deploy só após merge e aprovação explícita.

## Ordem de implementação (sequencial, uma issue por vez)

1. **REI-448** — Adicionar rotas das páginas do módulo
   - Adicionar entradas em `public/frame.php` para as páginas de listagem, cadastro, detalhe e admin.
   - Criar stubs vazios ou redirecionar para páginas futuras.

2. **REI-449** — Adicionar política de acesso das páginas
   - Definir perfis permitidos (ADMIN, CHEFIA, SERVIDOR_CARTORIO, SERVIDOR_GABINETE) em `AccessEvaluator` ou novo guard.

3. **REI-450** — Proteger APIs de leitura
   - Adicionar `ApiAccessGuard` nas APIs de listagem e consulta de expedições.

4. **REI-451** — Proteger APIs operacionais de mutação
   - Proteger endpoints de criar expedição, concluir tarefa, cancelar.

5. **REI-452** — Proteger APIs administrativas
   - Proteger manutenção de catálogos, modelos, alocação (ADMIN/CHEFIA).

6. **REI-453** — Aplicar validação CSRF
   - Garantir que todas as mutações POST/PUT/DELETE usem o token CSRF existente.

7. **REI-454** — Validar acesso por registro
   - Para APIs que operam em expedição específica, verificar se o usuário tem acesso ao processo ou à alocação.

8. **REI-455** — Adicionar Gestão de Expedições ao menu
   - Incluir item no menu lateral com ícone e visibilidade por perfil.

9. **REI-456** — Alinhar visibilidade com permissões
   - Ocultar itens do menu e botões conforme a matriz de perfis.

10. **REI-457** — Cobrir matriz de negação de rotas e APIs
    - Testes que confirmam que perfis não autorizados recebem 403/401.

## Verificação final
- Todos os 10 testes de autorização passam.
- Lint e php-lint limpos.
- Deploy de produção só após merge e ok explícito.

**Data do plano:** 2026-12-01
**Responsável:** Coordenador Geral (assistente)

Próximo passo: Iniciar REI-448 em worktree isolado.
