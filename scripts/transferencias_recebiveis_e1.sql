CREATE TABLE IF NOT EXISTS armazem_transferencias_recebiveis (
    extrato_id BIGINT UNSIGNED PRIMARY KEY,
    empresa_id INT NOT NULL,
    estado VARCHAR(20) NOT NULL,
    composicao MEDIUMTEXT NOT NULL,
    movimento_debito INT NULL,
    movimento_credito INT NULL,
    motivo VARCHAR(80) NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    atualizado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY (empresa_id,movimento_credito),
    UNIQUE KEY (empresa_id,movimento_debito),
    KEY (empresa_id,estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS armazem_transferencias_itens (
    quitacao_id BIGINT UNSIGNED PRIMARY KEY,
    extrato_id BIGINT UNSIGNED NOT NULL,
    FOREIGN KEY (extrato_id) REFERENCES armazem_transferencias_recebiveis(extrato_id),
    FOREIGN KEY (quitacao_id) REFERENCES armazem_quitacao_recebimentos(id)
) ENGINE=InnoDB;
