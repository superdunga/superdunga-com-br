-- Canal do principal. Sem chave cadastrada, nenhuma requisição é autorizada.
CREATE TABLE IF NOT EXISTS armazem_quitacao_agente (
    empresa_id INT NOT NULL PRIMARY KEY,
    publica_pem VARCHAR(1200) CHARACTER SET ascii NOT NULL,
    vinculado_em DATETIME NOT NULL,
    ultimo_contato DATETIME DEFAULT NULL,
    versao VARCHAR(24) CHARACTER SET ascii DEFAULT NULL,
    estado VARCHAR(20) CHARACTER SET ascii DEFAULT NULL
) ENGINE=InnoDB;
