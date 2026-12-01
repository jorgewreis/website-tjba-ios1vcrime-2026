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

-- ============================================================================
-- FIM DO SCHEMA
-- ============================================================================

-- Verificação das tabelas criadas
SHOW TABLES;
