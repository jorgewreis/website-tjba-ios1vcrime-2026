<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once dirname(__DIR__).'/app/helpers/Conection.php';
$pdo = Conection::getInstance()->getConnection();
$pdo->exec("CREATE TABLE IF NOT EXISTS cartas_reinicio_historico (
  id CHAR(36) NOT NULL,
  carta_id VARCHAR(64) NOT NULL,
  modulo VARCHAR(16) NOT NULL,
  reiniciada_por VARCHAR(64) NOT NULL,
  dados_json JSON NOT NULL,
  reiniciada_em DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_cartas_reinicio_historico_carta (modulo, carta_id, reiniciada_em)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
echo "Histórico de reinícios de cartas disponível.\n";
