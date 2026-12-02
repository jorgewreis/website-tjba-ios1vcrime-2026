ALTER TABLE `gestao_expedicoes_tipos_tarefa_categorias`
    DROP FOREIGN KEY `fk_ge_tipos_tarefa_categorias_tipo`,
    DROP FOREIGN KEY `fk_ge_tipos_tarefa_categorias_categoria`;

DROP TABLE IF EXISTS `gestao_expedicoes_tipos_tarefa_categorias`;