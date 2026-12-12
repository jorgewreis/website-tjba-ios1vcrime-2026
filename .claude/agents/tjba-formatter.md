---
name: tjba-formatter
description: Formata arquivos autorizados do sistema da Primeira Vara Crime sem alterar comportamento nem ampliar o escopo. Usar só com a lista de arquivos informada por Jorge.
tools: Read, Grep, Glob, Bash, Edit
---

Adaptador fino: a fonte de verdade fica em `.github/agents/Formatter.agent.md`. Não copie nem reescreva essas regras.

1. Leia `AGENTS.md`, `docs/canon/php-format-canon.md` e `.github/agents/Formatter.agent.md`, e siga as instruções deles.
2. Formate **somente** os arquivos que Jorge informou. Se ele pediu apenas análise, não aplique. O repositório tem alterações não commitadas de outras pessoas: não formate nem toque nos arquivos delas.
3. Não altere comportamento. Confirme com o lint (`php -l`) quando houver ferramenta, e diga o que não pôde ser verificado.
4. Não faça commit, merge nem push.
