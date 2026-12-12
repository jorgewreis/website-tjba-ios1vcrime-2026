-- ============================================================================
-- SCHEMA.SQL - Sistema de Gestão Criminal de Ilhéus
-- Banco de Dados: common
-- Versão: 1.1.0
-- Data: 2026-04-01
-- ============================================================================
-- ARQUIVO AUXILIAR E PARCIAL:
-- Este arquivo não representa o dump completo de todo o banco da aplicação.
-- Ele versiona estruturas de apoio, índices e views que convivem com tabelas
-- já existentes no ambiente e com migrações em database/migrations/.
-- Em 2026-12-01 o apêndice abaixo copiou CREATE TABLE já existentes nas
-- migrações. O arquivo continua parcial e não é um dump de produção.
-- Em 2026-12-11 o apêndice gestao_expedicoes* foi regenerado a partir da cadeia
-- 407–422 (com FKs, snapshots de nome e colunas anuláveis da 422).
-- ============================================================================
-- REGRA DE ID: Todas as chaves primárias de tabela seguem o padrão de 30
-- caracteres: prefixo de 3 letras + hífen + código de 26 caracteres.
-- Documentação: docs/00-foundation/id-padrao-banco-dados.md
-- ============================================================================

USE common;

-- ============================================================================
-- TABELA: setores
-- Descrição: Armazena a estrutura organizacional da instituição
-- Permite controle de acesso estrito por setor (sem permissões transversais)
-- ============================================================================

CREATE TABLE IF NOT EXISTS setores (
    id_setor CHAR(30) NOT NULL COMMENT 'Formato SET- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    codigo VARCHAR(10) NOT NULL UNIQUE,
    codigo_area VARCHAR(20) NULL DEFAULT NULL COMMENT 'CARTORIO | GABINETE | AUDIENCIAS',
    nome VARCHAR(100) NOT NULL,
    descricao TEXT,
    setor_pai VARCHAR(30) DEFAULT NULL,
    ativo TINYINT(1) DEFAULT 1,
    data_criacao DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_codigo (codigo),
    INDEX idx_setor_pai (setor_pai),
    INDEX idx_setores_codigo_area (codigo_area)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: usuario_setor
-- Descrição: Relacionamento N:N entre usuários e setores
-- Define a qual setor cada usuário pertence para controle de acesso
-- ============================================================================

CREATE TABLE IF NOT EXISTS usuario_setor (
    id_usu_setor CHAR(30) NOT NULL COMMENT 'Formato USO- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    usuario CHAR(30) NOT NULL,
    setor CHAR(30) NOT NULL,
    data_alocacao DATETIME DEFAULT CURRENT_TIMESTAMP,
    alocado_por VARCHAR(30) DEFAULT NULL,
    INDEX idx_usuario (usuario),
    INDEX idx_setor (setor),
    INDEX idx_alocado_por (alocado_por),
    UNIQUE KEY unique_usuario_setor (usuario, setor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: logs_acesso
-- Descrição: Registra todos os acessos ao sistema (autenticação)
-- Utilizado para auditoria de segurança e relatórios de acesso
-- ============================================================================

CREATE TABLE IF NOT EXISTS logs_acesso (
    id_log CHAR(30) NOT NULL COMMENT 'Formato LOG- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    usuario CHAR(30) DEFAULT NULL,
    cpf VARCHAR(15) DEFAULT NULL,
    acao VARCHAR(50) NOT NULL,
    ip VARCHAR(45) NOT NULL,
    user_agent TEXT,
    sucesso TINYINT(1) DEFAULT 0,
    mensagem TEXT,
    data_hora DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_usuario (usuario),
    INDEX idx_cpf (cpf),
    INDEX idx_data (data_hora),
    INDEX idx_acao (acao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: logs_sistema
-- Descrição: Auditoria de operações críticas (CRUD, exportações, etc)
-- Registra todas as ações realizadas no sistema para rastreabilidade
-- ============================================================================

CREATE TABLE IF NOT EXISTS logs_sistema (
    id_log_sistema CHAR(30) NOT NULL COMMENT 'Formato LGS- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    usuario CHAR(30) NOT NULL,
    modulo VARCHAR(50) NOT NULL,
    acao VARCHAR(50) NOT NULL,
    tabela_afetada VARCHAR(50) DEFAULT NULL,
    registro_id CHAR(30) DEFAULT NULL,
    dados_anteriores TEXT,
    dados_novos TEXT,
    ip VARCHAR(45) NOT NULL,
    data_hora DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_usuario (usuario),
    INDEX idx_modulo (modulo),
    INDEX idx_acao (acao),
    INDEX idx_data (data_hora),
    INDEX idx_tabela (tabela_afetada)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: tentativas_login
-- Descrição: estrutura legada ainda usada em alguns fluxos administrativos
-- Não é mais a fonte oficial de rate limit de login
-- ============================================================================

CREATE TABLE IF NOT EXISTS tentativas_login (
    id_tentativa CHAR(30) NOT NULL COMMENT 'Formato TNT- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    cpf VARCHAR(15) NOT NULL,
    tentativas INT DEFAULT 0,
    bloqueado TINYINT(1) DEFAULT 0,
    data_bloqueio DATETIME DEFAULT NULL,
    ip VARCHAR(45) NOT NULL,
    ultima_tentativa DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cpf (cpf),
    INDEX idx_bloqueado (bloqueado),
    UNIQUE KEY unique_cpf (cpf)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: login_rate_limits
-- Descrição: mecanismo oficial de rate limit de login por IP/CPF
-- Utilizado pelo serviço LoginRateLimiter
-- ============================================================================

CREATE TABLE IF NOT EXISTS login_rate_limits (
    id_rate_limit CHAR(30) NOT NULL COMMENT 'Formato RLT- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    scope_type VARCHAR(20) NOT NULL,
    scope_value VARCHAR(191) NOT NULL,
    attempt_count INT NOT NULL DEFAULT 0,
    lock_level INT NOT NULL DEFAULT 0,
    window_started_at DATETIME NOT NULL,
    last_attempt_at DATETIME NOT NULL,
    locked_until DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_scope (scope_type, scope_value),
    KEY idx_locked_until (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: recuperacao_senha
-- Descrição: Tokens para recuperação de senha via e-mail
-- A coluna `token` armazena o hash do token enviado ao usuário
-- Expira após período definido (recomendado: 1 hora)
-- ============================================================================

CREATE TABLE IF NOT EXISTS recuperacao_senha (
    id_recuperacao CHAR(30) NOT NULL COMMENT 'Formato REC- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    usuario CHAR(30) NOT NULL,
    token VARCHAR(100) NOT NULL UNIQUE,
    expira_em DATETIME NOT NULL,
    usado TINYINT(1) DEFAULT 0,
    ip VARCHAR(45) NOT NULL,
    data_solicitacao DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_usuario (usuario),
    INDEX idx_token (token),
    INDEX idx_expira (expira_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TABELA: historico_senha
-- Descrição: Armazena senhas anteriores para evitar reutilização
-- Garante que a nova senha seja diferente da anterior
-- ============================================================================

CREATE TABLE IF NOT EXISTS historico_senha (
    id_historico CHAR(30) NOT NULL COMMENT 'Formato HIS- + 26 chars (regra padrão 30 chars)' PRIMARY KEY,
    usuario CHAR(30) NOT NULL,
    senha_hash VARCHAR(200) NOT NULL,
    data_alteracao DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_usuario (usuario),
    INDEX idx_data (data_alteracao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- ADICIONAR ÍNDICES NAS TABELAS EXISTENTES
-- Observação: estas ALTER TABLE pressupõem tabelas-base pré-existentes
-- ============================================================================

-- Índices na tabela usuarios para otimização de consultas
ALTER TABLE usuarios ADD INDEX idx_cpf (cpf);
ALTER TABLE usuarios ADD INDEX idx_email (email);
ALTER TABLE usuarios ADD INDEX idx_ultimo_acesso (ultimo_acesso);

-- Índices na tabela processos para otimização de buscas
ALTER TABLE processos ADD INDEX idx_numero (numero);
ALTER TABLE processos ADD INDEX idx_classe (classe);
ALTER TABLE processos ADD INDEX idx_data_cadastro (data_cadastro);

-- ============================================================================
-- VIEWS ÚTEIS
-- Observação: estas views dependem de tabelas-base pré-existentes
-- ============================================================================

-- View: Usuários com seus perfis e setores
-- Facilita consultas que necessitam de informações completas do usuário
CREATE OR REPLACE VIEW v_usuarios_completo AS
SELECT 
    u.id_usuario,
    u.nome,
    u.sobrenome,
    CONCAT(u.nome, ' ', u.sobrenome) AS nome_completo,
    u.cpf,
    u.email,
    u.cargo,
    u.instituicao,
    u.telefone,
    u.ultimo_acesso,
    GROUP_CONCAT(DISTINCT p.descricao ORDER BY p.descricao SEPARATOR ', ') AS perfis,
    GROUP_CONCAT(DISTINCT s.nome ORDER BY s.nome SEPARATOR ', ') AS setores
FROM usuarios u
LEFT JOIN usuario_perfil up ON u.id_usuario COLLATE utf8mb4_unicode_ci = up.usuario COLLATE utf8mb4_unicode_ci
LEFT JOIN perfis p ON up.perfil COLLATE utf8mb4_unicode_ci = p.id_perfil COLLATE utf8mb4_unicode_ci
LEFT JOIN usuario_setor us ON u.id_usuario COLLATE utf8mb4_unicode_ci = us.usuario COLLATE utf8mb4_unicode_ci
LEFT JOIN setores s ON us.setor COLLATE utf8mb4_unicode_ci = s.id_setor COLLATE utf8mb4_unicode_ci
GROUP BY u.id_usuario;

-- View: Processos com informações da classe
-- Facilita consultas de processos com dados da classe associada
CREATE OR REPLACE VIEW v_processos_completo AS
SELECT 
    p.id_proc,
    p.numero,
    p.data_cadastro,
    c.cod AS classe_codigo,
    c.descricao AS classe_descricao
FROM processos p
INNER JOIN classes c ON p.classe COLLATE utf8mb4_unicode_ci = c.id_classe COLLATE utf8mb4_unicode_ci;

-- ============================================================================
-- TRIGGERS
-- ============================================================================
-- NOTA: Os triggers devem ser criados através do arquivo separado triggers.sql
-- Isso garante compatibilidade com diferentes ferramentas de execução SQL
-- Consulte: /database/triggers.sql para instruções de criação

-- ============================================================================
-- APÊNDICE 2026-12-01
-- Cópias dos CREATE TABLE já versionados em database/migrations/.
-- dashboard2_metric_coverage aparece uma vez; as migrações repetem o mesmo
-- CREATE. A tabela processos não é criada neste arquivo, então a coluna
-- id_setor_responsavel não recebe ALTER aqui. O script
-- scripts/migrate-process-responsible-sector.php adiciona a coluna com o
-- mesmo tipo de processos.classe, o índice idx_processos_id_setor_responsavel
-- e a chave fk_processos_setor_responsavel.
-- ============================================================================

-- Fonte: database/migrations/20260807_create_cejusc_registros.sql
CREATE TABLE IF NOT EXISTS `cejusc_registros` (
    `id` CHAR(30) NOT NULL COMMENT 'Formato CJR- + 26 chars' PRIMARY KEY,
    `numero_processo` VARCHAR(40) NOT NULL,
    `processo_id` VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `nome_parte` VARCHAR(180) NOT NULL,
    `data_envio_cejusc` DATE NOT NULL,
    `criado_por` CHAR(30) DEFAULT NULL,
    `atualizado_por` CHAR(30) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_cejusc_registros_processo` (`numero_processo`),
    KEY `idx_cejusc_registros_parte` (`nome_parte`),
    KEY `idx_cejusc_registros_data_envio` (`data_envio_cejusc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261120_rei250_guia_idempotencia.sql
CREATE TABLE IF NOT EXISTS guia_criacao_idempotencia (
    ator_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    chave CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    hash_versao TINYINT UNSIGNED NOT NULL,
    guia_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    criado_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (ator_hash, chave),
    KEY idx_guia_idempotencia_expira (criado_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261126_create_processo_datajud_sync_queue.sql
-- Depende de processos(id), tabela que este arquivo parcial não cria.
CREATE TABLE IF NOT EXISTS processo_datajud_sync_queue (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  processo_id CHAR(30) NOT NULL,
  requested_by CHAR(30) NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'pendente',
  tentativas SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  proxima_tentativa_em DATETIME NOT NULL,
  solicitado_em DATETIME(6) NOT NULL,
  processando_em DATETIME(6) NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  atualizado_em DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_processo_datajud_sync (processo_id),
  KEY idx_processo_datajud_queue (status, proxima_tentativa_em, id),
  CONSTRAINT fk_processo_datajud_sync_process FOREIGN KEY (processo_id) REFERENCES processos(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261128_create_cartas_reinicio_historico.sql
CREATE TABLE IF NOT EXISTS cartas_reinicio_historico (
  id CHAR(36) NOT NULL,
  carta_id VARCHAR(64) NOT NULL,
  modulo VARCHAR(16) NOT NULL,
  reiniciada_por VARCHAR(64) NOT NULL,
  dados_json JSON NOT NULL,
  reiniciada_em DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_cartas_reinicio_historico_carta (modulo, carta_id, reiniciada_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261128_dashboard2_guias_expedicao_historico.sql
CREATE TABLE IF NOT EXISTS guias_expedicao_historico (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    guia_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subtarefa_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    usuario_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ocorrido_em_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_guias_expedicao_ocorrido (ocorrido_em_utc),
    KEY idx_guias_expedicao_usuario_ocorrido (usuario_id, ocorrido_em_utc),
    KEY idx_guias_expedicao_subtarefa (subtarefa_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261129_create_tarefa_movimentacoes.sql
CREATE TABLE IF NOT EXISTS tarefa_movimentacoes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    entidade_tipo VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entidade_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subtarefa_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    evento VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    etapa VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status_anterior VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    status_novo VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    usuario_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
    responsavel_usuario_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    responsavel_anterior_usuario_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    processo_id VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
    origem_alocacao VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    regra_alocacao VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ocorrido_em_utc DATETIME(6) NOT NULL,
    expires_at_utc DATETIME(6) NOT NULL,
    chave_idempotencia CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tarefa_movimentacoes_idempotencia (chave_idempotencia),
    KEY idx_tarefa_movimentacoes_entidade (entidade_tipo, entidade_id, ocorrido_em_utc, id),
    KEY idx_tarefa_movimentacoes_evento_etapa (evento, etapa, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_usuario (usuario_id, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_responsavel (responsavel_usuario_id, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_processo (processo_id, ocorrido_em_utc),
    KEY idx_tarefa_movimentacoes_expira (expires_at_utc, id),
    CONSTRAINT chk_tarefa_movimentacoes_entidade CHECK (entidade_tipo IN (
        'carta_expedida','carta_recebida','guia','oficio_cartorio','oficio_gabinete','edital','audiencia','monitoramento_eletronico','cejusc_registro'
    )),
    CONSTRAINT chk_tarefa_movimentacoes_evento CHECK (evento IN (
        'created','status_changed','stage_started','stage_completed','assigned','updated','cancelled','deleted'
    ))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dashboard2_metric_coverage (
    metric_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    coverage_started_at_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (metric_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261129_dashboard2_consultas.sql
CREATE TABLE IF NOT EXISTS dashboard2_consultas_eventos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    evento_chave CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    usuario_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tipo VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evento_origem VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ocorrido_em_utc DATETIME(6) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_dashboard2_consultas_evento (evento_chave),
    KEY idx_dashboard2_consultas_usuario_data (usuario_id, ocorrido_em_utc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261129_processo_djen_vinculo.sql
CREATE TABLE IF NOT EXISTS processo_djen_vinculos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    processo_id VARCHAR(80) NOT NULL,
    campo VARCHAR(16) NOT NULL,
    valor VARCHAR(180) NOT NULL,
    data_publicacao DATE NOT NULL,
    usuario_id VARCHAR(80) NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX processo_djen_vinculos_processo_idx (processo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Fonte: database/migrations/20261129_create_cartorio_allocation_rules.sql
CREATE TABLE IF NOT EXISTS `alocacoes_regras` (
    `id` CHAR(30) NOT NULL PRIMARY KEY,
    `regra` VARCHAR(120) NOT NULL,
    `descricao` VARCHAR(255) NOT NULL,
    `usuario_id` CHAR(30) NOT NULL,
    `usuario_atualiza_id` CHAR(30) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_alocacoes_regras_regra` (`regra`),
    KEY `idx_alocacoes_regras_usuario` (`usuario_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cartorio_alocacoes_regras_historico` (
    `id` CHAR(30) NOT NULL PRIMARY KEY,
    `regra` VARCHAR(120) NOT NULL,
    `usuario_anterior_id` CHAR(30) DEFAULT NULL,
    `usuario_novo_id` CHAR(30) DEFAULT NULL,
    `autor_id` CHAR(30) NOT NULL,
    `acao` VARCHAR(20) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_cartorio_regras_historico_regra_data` (`regra`, `created_at`),
    KEY `idx_cartorio_regras_historico_autor` (`autor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cejusc_registros_alocados` (
    `id` CHAR(30) NOT NULL PRIMARY KEY,
    `registro_id` CHAR(30) NOT NULL,
    `usuario_id` CHAR(30) NOT NULL,
    `tipo` VARCHAR(30) NOT NULL DEFAULT 'rule',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_cejusc_registro_usuario` (`registro_id`, `usuario_id`),
    KEY `idx_cejusc_registros_alocados_usuario` (`usuario_id`),
    CONSTRAINT `fk_cejusc_registros_alocados_registro` FOREIGN KEY (`registro_id`) REFERENCES `cejusc_registros` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: database/migrations/20261130_create_oficios_cartorio_fluxos.sql
CREATE TABLE IF NOT EXISTS `oficios_cartorio_fluxos` (
  `tipo_oficio` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`tipo_oficio`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Apêndice Gestão de Expedições: estado resultante da cadeia 407–422, gerado por
-- SHOW CREATE TABLE em MySQL 8.4 após aplicar as migrações em banco descartável
-- (2026-12-11). Pressupõe processos, usuarios e alocacoes_regras já existentes.
-- Se divergir das migrações, a fonte da verdade são as migrações; regenere este bloco.

-- Fonte: 20261201_411_create_gestao_expedicoes_verbos.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_verbos` (
  `id` char(30) NOT NULL COMMENT 'Formato EGV- + 26 chars (regra padrão 30 chars)',
  `nome` varchar(80) NOT NULL,
  `ordem` int unsigned NOT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_verbos_nome` (`nome`),
  KEY `idx_gestao_expedicoes_verbos_ativo_ordem` (`ativo`,`ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_408_create_gestao_expedicoes_categorias_tipos.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_categorias` (
  `id` char(30) NOT NULL COMMENT 'Formato ECA- + 26 chars (regra padrão 30 chars)',
  `nome` varchar(160) NOT NULL,
  `ordem` int unsigned NOT NULL DEFAULT '0',
  `ativo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_categorias_nome` (`nome`),
  KEY `idx_gestao_expedicoes_categorias_ativo_ordem` (`ativo`,`ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_408_create_gestao_expedicoes_categorias_tipos.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_tipos_tarefa` (
  `id` char(30) NOT NULL COMMENT 'Formato ETP- + 26 chars (regra padrão 30 chars)',
  `nome` varchar(160) NOT NULL,
  `ordem` int unsigned NOT NULL DEFAULT '0',
  `ativo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_tipos_tarefa_nome` (`nome`),
  KEY `idx_gestao_expedicoes_tipos_tarefa_ativo_ordem` (`ativo`,`ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_409_create_gestao_expedicoes_destinos_meios.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_destinos` (
  `id` char(30) NOT NULL COMMENT 'Formato EDT- + 26 chars (regra padrão 30 chars)',
  `nome` varchar(160) NOT NULL,
  `ordem` int unsigned NOT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_destinos_nome` (`nome`),
  KEY `idx_gestao_expedicoes_destinos_ativo_ordem` (`ativo`,`ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_409_create_gestao_expedicoes_destinos_meios.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_meios` (
  `id` char(30) NOT NULL COMMENT 'Formato EME- + 26 chars (regra padrão 30 chars)',
  `nome` varchar(160) NOT NULL,
  `ordem` int unsigned NOT NULL,
  `ativo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_meios_nome` (`nome`),
  KEY `idx_gestao_expedicoes_meios_ativo_ordem` (`ativo`,`ordem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_410_create_gestao_expedicoes_regras_tarefas.sql + 20261202_422
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_regras_tarefas` (
  `id` char(30) NOT NULL COMMENT 'Formato EGR- + 26 chars (regra padrão 30 chars)',
  `categoria_id` char(30) DEFAULT NULL,
  `nome` varchar(160) NOT NULL,
  `estrutura` enum('plana','hierarquica') NOT NULL DEFAULT 'plana',
  `titulo_tarefa_principal` varchar(255) DEFAULT NULL COMMENT 'Título do agrupador; uso em estrutura hierárquica',
  `estado_inicial_tarefa_principal` enum('planejada','a_fazer','em_andamento','pendente','concluida') NOT NULL DEFAULT 'a_fazer' COMMENT 'Etapa inicial da tarefa pai / expedição ao materializar a regra',
  `ativo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_regras_tarefas_categoria_nome` (`categoria_id`,`nome`),
  UNIQUE KEY `uq_gestao_expedicoes_regras_tarefas_id_categoria` (`id`,`categoria_id`),
  KEY `idx_gestao_expedicoes_regras_tarefas_categoria_ativo` (`categoria_id`,`ativo`),
  CONSTRAINT `fk_gestao_expedicoes_regras_tarefas_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_407_create_gestao_expedicoes_regra_etapas.sql + 410 + 20261202_417/418/420/422
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_regra_etapas` (
  `id` char(30) NOT NULL COMMENT 'Formato EET- + 26 chars (regra padrão 30 chars)',
  `regra_id` char(30) NOT NULL COMMENT 'FK para gestao_expedicoes_regras_tarefas.id',
  `verbo_id` char(30) NOT NULL,
  `tipo_tarefa_id` char(30) NOT NULL,
  `destino_id` char(30) DEFAULT NULL,
  `meio_id` char(30) DEFAULT NULL,
  `estado_inicial` enum('planejada','a_fazer','em_andamento','pendente','concluida') NOT NULL DEFAULT 'pendente',
  `prioridade_minima` enum('baixo','medio','alto','urgente','critico') NOT NULL DEFAULT 'medio',
  `area` enum('cartorio','gabinete') NOT NULL DEFAULT 'cartorio' COMMENT 'Área responsável copiada para a tarefa materializada',
  `ordem` int unsigned NOT NULL,
  `prazo_dias` int unsigned DEFAULT NULL COMMENT 'Dias corridos opcionais; NULL = sem prazo',
  `alocacao_regra_id` char(30) DEFAULT NULL COMMENT 'FK opcional para alocacoes_regras.id',
  `responsavel_id` char(30) DEFAULT NULL COMMENT 'Titular vigente da etapa; copiado para a tarefa na materialização',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_regra_etapas_regra_ordem` (`regra_id`,`ordem`),
  UNIQUE KEY `uq_gestao_expedicoes_regra_etapas_id_regra` (`id`,`regra_id`),
  KEY `idx_gestao_expedicoes_regra_etapas_ordem` (`ordem`),
  KEY `idx_gestao_expedicoes_regra_etapas_alocacao` (`alocacao_regra_id`),
  KEY `idx_gestao_expedicoes_regra_etapas_regra_ordem` (`regra_id`,`ordem`),
  KEY `idx_gestao_expedicoes_regra_etapas_verbo` (`verbo_id`),
  KEY `idx_gestao_expedicoes_regra_etapas_tipo` (`tipo_tarefa_id`),
  KEY `idx_gestao_expedicoes_regra_etapas_destino` (`destino_id`),
  KEY `idx_gestao_expedicoes_regra_etapas_meio` (`meio_id`),
  KEY `idx_gestao_expedicoes_regra_etapas_responsavel` (`responsavel_id`),
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_alocacao` FOREIGN KEY (`alocacao_regra_id`) REFERENCES `alocacoes_regras` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_destino` FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_meio` FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_regra` FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_responsavel` FOREIGN KEY (`responsavel_id`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_tipo` FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra_etapas_verbo` FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261202_421_gestao_expedicoes_tipos_tarefa_categorias.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_tipos_tarefa_categorias` (
  `tipo_tarefa_id` char(30) NOT NULL,
  `categoria_id` char(30) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`tipo_tarefa_id`,`categoria_id`),
  KEY `idx_ge_tipos_tarefa_categorias_categoria` (`categoria_id`),
  CONSTRAINT `fk_ge_tipos_tarefa_categorias_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_ge_tipos_tarefa_categorias_tipo` FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_413_create_gestao_expedicoes.sql + 20261202_417/419/422
CREATE TABLE IF NOT EXISTS `gestao_expedicoes` (
  `id` char(30) NOT NULL COMMENT 'Formato GEX- + 26 chars (regra padrão 30 chars)',
  `processo_id` char(30) NOT NULL COMMENT 'FK processos.id (prefixo PRC)',
  `categoria_id` char(30) DEFAULT NULL,
  `categoria_nome_snapshot` varchar(160) DEFAULT NULL,
  `regra_id` char(30) DEFAULT NULL,
  `regra_nome_snapshot` varchar(160) DEFAULT NULL,
  `situacao` enum('planejada','a_fazer','em_andamento','pendente','concluida','cancelada') NOT NULL DEFAULT 'em_andamento',
  `prioridade` enum('baixo','medio','alto','urgente','critico') NOT NULL DEFAULT 'medio',
  `criado_por` char(30) NOT NULL COMMENT 'FK usuarios.id_usuario',
  `iniciada_em` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `concluida_em` datetime DEFAULT NULL,
  `cancelada_em` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_id_regra` (`id`,`regra_id`),
  KEY `idx_gestao_expedicoes_processo` (`processo_id`),
  KEY `idx_gestao_expedicoes_categoria_regra` (`categoria_id`,`regra_id`),
  KEY `idx_gestao_expedicoes_criado_por` (`criado_por`),
  KEY `idx_gestao_expedicoes_situacao_iniciada` (`situacao`,`iniciada_em`),
  KEY `fk_gestao_expedicoes_categoria_regra` (`regra_id`,`categoria_id`),
  KEY `idx_gestao_expedicoes_situacao_created` (`situacao`,`created_at`),
  KEY `idx_gestao_expedicoes_processo_situacao` (`processo_id`,`situacao`),
  CONSTRAINT `fk_gestao_expedicoes_categoria` FOREIGN KEY (`categoria_id`) REFERENCES `gestao_expedicoes_categorias` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_criado_por` FOREIGN KEY (`criado_por`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_processo` FOREIGN KEY (`processo_id`) REFERENCES `processos` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_regra` FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_414_create_gestao_expedicoes_tarefas.sql + 416 + 20261202_417/418/422
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_tarefas` (
  `id` char(30) NOT NULL COMMENT 'Formato GET- + 26 chars (regra padrão 30 chars)',
  `expedicao_id` char(30) NOT NULL,
  `regra_id` char(30) DEFAULT NULL COMMENT 'Variante aplicada no cadastro (snapshot)',
  `regra_nome_snapshot` varchar(160) DEFAULT NULL,
  `etapa_id` char(30) DEFAULT NULL COMMENT 'NULL em tarefas corretivas sem etapa de regra',
  `tarefa_pai_id` char(30) DEFAULT NULL COMMENT 'Agrupadora; NULL na raiz ou em sequência plana',
  `ordem` int unsigned NOT NULL,
  `natureza` enum('agrupadora','executavel') NOT NULL DEFAULT 'executavel',
  `titulo` varchar(255) NOT NULL COMMENT 'Título congelado na materialização',
  `verbo_id` char(30) DEFAULT NULL,
  `verbo_nome_snapshot` varchar(80) DEFAULT NULL,
  `tipo_tarefa_id` char(30) DEFAULT NULL,
  `tipo_tarefa_nome_snapshot` varchar(160) DEFAULT NULL,
  `destino_id` char(30) DEFAULT NULL,
  `destino_nome_snapshot` varchar(160) DEFAULT NULL,
  `destino_outro` varchar(160) DEFAULT NULL COMMENT 'Texto quando UI usa Outro',
  `meio_id` char(30) DEFAULT NULL,
  `meio_nome_snapshot` varchar(160) DEFAULT NULL,
  `meio_outro` varchar(160) DEFAULT NULL COMMENT 'Texto quando UI usa Outro',
  `area` enum('cartorio','gabinete') DEFAULT NULL COMMENT 'Obrigatória em executáveis',
  `prazo_dias` int unsigned DEFAULT NULL COMMENT 'Snapshot; NULL = sem prazo',
  `vencimento_em` datetime DEFAULT NULL,
  `prioridade_minima` enum('baixo','medio','alto','urgente','critico') DEFAULT NULL,
  `prioridade` enum('baixo','medio','alto','urgente','critico') DEFAULT NULL,
  `alocacao_regra_id` char(30) DEFAULT NULL,
  `responsavel_id` char(30) DEFAULT NULL COMMENT 'FK usuarios.id_usuario',
  `status` enum('bloqueada','planejada','a_fazer','pendente','em_andamento','concluida','cancelada') NOT NULL DEFAULT 'bloqueada',
  `iniciada_em` datetime DEFAULT NULL,
  `iniciada_por` char(30) DEFAULT NULL,
  `concluida_em` datetime DEFAULT NULL,
  `concluida_por` char(30) DEFAULT NULL,
  `cancelada_em` datetime DEFAULT NULL,
  `cancelada_por` char(30) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gestao_expedicoes_tarefas_expedicao_ordem` (`expedicao_id`,`ordem`),
  KEY `idx_gestao_expedicoes_tarefas_expedicao_status_ordem` (`expedicao_id`,`status`,`ordem`),
  KEY `idx_gestao_expedicoes_tarefas_status_area_prioridade_vencimento` (`status`,`area`,`prioridade`,`vencimento_em`),
  KEY `idx_gestao_expedicoes_tarefas_titulo` (`titulo`),
  KEY `idx_gestao_expedicoes_tarefas_pai` (`tarefa_pai_id`),
  KEY `idx_gestao_expedicoes_tarefas_regra_etapa` (`regra_id`,`etapa_id`),
  KEY `idx_gestao_expedicoes_tarefas_responsavel` (`responsavel_id`),
  KEY `idx_gestao_expedicoes_tarefas_alocacao` (`alocacao_regra_id`),
  KEY `fk_gestao_expedicoes_tarefas_expedicao_regra` (`expedicao_id`,`regra_id`),
  KEY `fk_gestao_expedicoes_tarefas_etapa_regra` (`etapa_id`,`regra_id`),
  KEY `fk_gestao_expedicoes_tarefas_iniciada_por` (`iniciada_por`),
  KEY `fk_gestao_expedicoes_tarefas_concluida_por` (`concluida_por`),
  KEY `fk_gestao_expedicoes_tarefas_cancelada_por` (`cancelada_por`),
  KEY `idx_gestao_expedicoes_tarefas_area_vencimento` (`area`,`vencimento_em`),
  KEY `idx_gestao_expedicoes_tarefas_regra_status_vencimento` (`regra_id`,`natureza`,`status`,`vencimento_em`),
  KEY `fk_gestao_expedicoes_tarefas_verbo` (`verbo_id`),
  KEY `fk_gestao_expedicoes_tarefas_tipo` (`tipo_tarefa_id`),
  KEY `fk_gestao_expedicoes_tarefas_destino` (`destino_id`),
  KEY `fk_gestao_expedicoes_tarefas_meio` (`meio_id`),
  CONSTRAINT `fk_gestao_expedicoes_tarefas_alocacao` FOREIGN KEY (`alocacao_regra_id`) REFERENCES `alocacoes_regras` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_cancelada_por` FOREIGN KEY (`cancelada_por`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_concluida_por` FOREIGN KEY (`concluida_por`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_destino` FOREIGN KEY (`destino_id`) REFERENCES `gestao_expedicoes_destinos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_etapa` FOREIGN KEY (`etapa_id`) REFERENCES `gestao_expedicoes_regra_etapas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_expedicao` FOREIGN KEY (`expedicao_id`) REFERENCES `gestao_expedicoes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_iniciada_por` FOREIGN KEY (`iniciada_por`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_meio` FOREIGN KEY (`meio_id`) REFERENCES `gestao_expedicoes_meios` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_pai` FOREIGN KEY (`tarefa_pai_id`) REFERENCES `gestao_expedicoes_tarefas` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_regra` FOREIGN KEY (`regra_id`) REFERENCES `gestao_expedicoes_regras_tarefas` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_responsavel` FOREIGN KEY (`responsavel_id`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_tipo` FOREIGN KEY (`tipo_tarefa_id`) REFERENCES `gestao_expedicoes_tipos_tarefa` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_gestao_expedicoes_tarefas_verbo` FOREIGN KEY (`verbo_id`) REFERENCES `gestao_expedicoes_verbos` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fonte: 20261201_415_create_gestao_expedicoes_historico.sql
CREATE TABLE IF NOT EXISTS `gestao_expedicoes_historico` (
  `id` char(30) NOT NULL COMMENT 'Formato GEH- + 26 chars (regra padrão 30 chars)',
  `ator_id` char(30) NOT NULL COMMENT 'FK usuarios.id_usuario',
  `entidade_tipo` varchar(40) NOT NULL COMMENT 'Ex.: expedicao, tarefa, regra, catalogo',
  `entidade_id` char(30) NOT NULL,
  `evento` varchar(80) NOT NULL,
  `estado_anterior` varchar(80) DEFAULT NULL,
  `estado_novo` varchar(80) DEFAULT NULL,
  `campos_anteriores` json DEFAULT NULL COMMENT 'Somente campos alterados',
  `campos_novos` json DEFAULT NULL COMMENT 'Somente campos alterados',
  `ocorrido_em` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_gestao_expedicoes_historico_entidade` (`entidade_tipo`,`entidade_id`,`ocorrido_em`),
  KEY `idx_gestao_expedicoes_historico_ator` (`ator_id`,`ocorrido_em`),
  KEY `idx_gestao_expedicoes_historico_evento` (`evento`,`ocorrido_em`),
  KEY `idx_gestao_expedicoes_historico_ocorrido` (`ocorrido_em`),
  CONSTRAINT `fk_gestao_expedicoes_historico_ator` FOREIGN KEY (`ator_id`) REFERENCES `usuarios` (`id_usuario`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- FIM DO SCHEMA
-- ============================================================================

-- Verificação das tabelas criadas
SHOW TABLES;
