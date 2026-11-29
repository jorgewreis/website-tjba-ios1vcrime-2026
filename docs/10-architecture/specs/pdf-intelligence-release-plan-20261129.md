# PDF Intelligence — auditoria e plano de entrega

Data: 29/11/2026. Escopo: WebApp da 1ª Vara Crime de Ilhéus, candidato [PR #612](https://github.com/jorgewreis/website-tjba-ios1vcrime-2026/pull/612). Este documento organiza a entrega; não é homologação nem autorização para publicar.

## Estado auditado

| Item | Evidência e situação | Ação |
| --- | --- | --- |
| Site | O PR está aberto. O workflow de produção consultado executou para `main` em outro SHA; não comprova publicação do candidato nem inspeção autenticada. A flag `PDF_INTELLIGENCE_ENABLED` tem padrão `0` no código. | Verificar SHA implantado e ativação separadamente após integração autorizada. |
| Base e revisão | Na consulta, o PR em `fb99baf7` estava conflitante com o avanço de `main`; 38 checks daquele HEAD passaram. O diff auditado continha 473 arquivos, em boa parte assets. | Conciliar base preservando trabalho concorrente; revisar o novo diff e repetir checks no SHA final. |
| Conversor existente | O candidato também modifica a ferramenta anterior para servir dependências locais e usar `isEvalSupported: false`; portanto, mesmo com a nova flag desligada, há alteração no legado. Regressão sintética existente passou, sem prova autenticada em produção. | Revisar e validar explicitamente os dois fluxos; manter rollback do legado. |
| Experimental | Há modalidades rápida, OCR e híbrida, processamento local, visualização, relatório, JSON e ZIP. Testes sintéticos e navegador demonstram cenários específicos, não fidelidade universal. | Validar fluxo autenticado, acessibilidade, estabilidade e limites com fixtures revisadas antes de ativar. |
| Anotações | Carimbo e nota fictícios demonstraram diferença entre conteúdo nativo e anotações; a prévia inicialmente ocultava aparência de carimbo. Correção em validação neste checkout. | Exigir aviso no resultado e verificar aparência no canvas; notas e campos que não tenham aparência exigem leitor completo. |
| Dependências OCR | Foram identificados componentes JavaScript e obtidos textos de licença para revisão. O inventário do WASM e a discrepância de licença do modelo português não estão resolvidos. Desativar uma flag não retira os arquivos do pacote distribuído. | Concluir proveniência e notices, ou preparar pacote alternativo sem os ativos não liberados e validar novamente. Não declarar OCR pronto para redistribuição antes disso. |
| E2E | O check `auth-e2e` visível no PR não comprova a jornada PDF protegida. O runner dedicado de autenticação é separado e depende de ambiente isolado e atestação. | Executar a jornada da rota e OCR no SHA candidato em isolamento comprovado, sem dados reais; registrar evidência. |
| OXR | Não há gateway privado nem infraestrutura compatível comprovados. A flag avançada não constitui integração homologada. O aviso agora distingue o processamento local do envio ao gateway da aplicação e orienta confirmar destino e retenção. | Manter desabilitado; antes de habilitar, comprovar serviço privado, política efetiva de destino e retenção, autenticação, isolamento, limites e resposta real. |
| Qualidade | Benchmark sintético degradado anterior preservou 43 de 45 campos críticos; erros não são necessariamente anunciados pela confiança. Há alerta de revisão humana. | Ampliar corpus e gabaritos revisados; medir campos, estrutura, tempo, memória e falhas. Não inferir acurácia de acervo real. |

## Plano sequencial

1. **Fechar auditoria e correções críticas.** Registrar reprodução e solução para anotações; testar PDF.js real, prévia, Markdown, cancelamento e regressão. Revisar segurança de bibliotecas e escopo de distribuição. Aceite: evidências reproduzíveis em PDFs fictícios e limitações explícitas.
2. **Preparar primeira entrega.** Concluir revisão de licenças do OCR e dependências, ou montar e revisar uma entrega separada sem os ativos não liberados. Conciliar o PR com `main`, examinar alterações do conversor original e executar CI do commit final. Aceite: nenhum bloqueio crítico de redistribuição, conflitos resolvidos e checks pertinentes verdes.
3. **Homologar antes de ativar.** Executar em ambiente descartável a jornada autenticada de acesso, processamento, downloads e regressão do legado; confirmar bloqueio de acessos não autorizados e ausência de envio externo. Conferir o procedimento de rollback, configuração e restrições do host. O E2E em `main` e o deploy são workflows independentes e não devem ser tratados como gate automático um do outro.
4. **Publicar e verificar.** Após a revisão e autorização aplicáveis, acompanhar merge e deploy; verificar SHA e flag no destino e testar a interface com dados fictícios. Registrar resultado e preservar a ferramenta anterior até homologação formal. Se qualquer gate falhar, manter a flag desativada e usar o rollback documentado.
5. **Melhorar qualidade e OXR.** Ampliar corpus e medições, tratar falhas reproduzidas e avaliar PaddleOCR. Implantar OXR apenas em infraestrutura privada compatível, sem serviços externos pagos, com isolamento e resposta real verificada; comparar resultados sem substituir silenciosamente campos divergentes.

Na verificação de 29/11/2026, o runner dedicado exigia chave Ed25519 correspondente à âncora pública, indisponível no ambiente local. O secret existe no Environment do GitHub, mas a API consultada não apresentou regras de proteção nem restrição de branches para esse Environment; as APIs de proteção clássica e regras efetivas de `main` não exibiram proteção. Isso não prova ausência de controles externos. Não expor o secret a um workflow de PR ou código não revisado; qualquer mecanismo anterior ao merge exige desenho de confiança e revisão próprios. O resultado do E2E para o SHA candidato permanece pendente.

## Limites

A execução automática de código em documentos hostis, a exibição de todas as variantes de anotação, a precisão sobre documentos reais, o pico de RAM/VRAM e a infraestrutura efetiva de OXR não estão comprovados. Não usar documentos processuais reais em desenvolvimento ou homologação. Evidências, benchmarks anteriores e decisões técnicas detalhadas estão em [auditoria do motor](pdf-intelligence-engine-audit-20261127.md).
