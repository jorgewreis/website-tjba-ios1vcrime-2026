# Vínculo de dados públicos à ficha

O botão de vínculo reconsulta as fontes no servidor, compara os valores apresentados e preenche somente campos vazios, sob autorização setorial e bloqueio transacional. O vínculo DJEN depende de `database/migrations/20261129_processo_djen_vinculo.sql`; sem o esquema, a API recusa a gravação. A migração não é executada pelo fluxo automático de deploy.

Antes de aplicar em produção, siga `docs/90-releases/deploy-producao.md`: confira capacidade e janela, obtenha backup privado atualizado e prove sua restauração em instância isolada. Verifique a versão do banco e homologue a migração e sua reaplicação na mesma versão e no esquema restaurado; o teste em MySQL 8.4 sintético não comprova compatibilidade com outro servidor. O arquivo exige `ALGORITHM=INSTANT`, usa lock com tempo limitado e recusa esquema ou motor incompatível.

Depois da migração e publicação, teste a consulta autenticada e o vínculo com registro e permissão adequados, sem substituir campos já preenchidos. Em reversão de código preserve a tabela e a opção `djen` do enum; apagar registros de proveniência ou converter a origem automaticamente perderia histórico. A restrição observada pelo DataJud é guardada na sessão atual, não compartilhada entre sessões. Uma consulta abruptamente interrompida pode manter um bloqueio naquela sessão até ela terminar.
