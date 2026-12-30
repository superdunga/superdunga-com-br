-- Controle local. A instalação não agenda, habilita ou envia baixas.
CREATE TABLE IF NOT EXISTS armazem_quitacao_requisicoes (
    nonce CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    expira BIGINT NOT NULL,
    KEY validade (expira)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS armazem_quitacao_taxas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    origem VARCHAR(64) NOT NULL,
    CMCONTADOR INT NOT NULL,
    conta INT NOT NULL,
    data_prevista DATE NOT NULL,
    tipoes INT NOT NULL DEFAULT 147,
    valor DECIMAL(16,2) NOT NULL,
    estado VARCHAR(24) NOT NULL DEFAULT 'PREPARADA',
    movcontador BIGINT DEFAULT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY movimento (empresa_id,movcontador),
    KEY pendentes (empresa_id,estado,data_prevista)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS armazem_quitacao_recebimentos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    origem VARCHAR(64) NOT NULL,
    CMCONTADOR INT NOT NULL,
    recebimento_id BIGINT NOT NULL,
    CRCONTADOR BIGINT NOT NULL,
    regstamp DATETIME(6) NOT NULL,
    data_prevista DATE NOT NULL,
    containterm INT DEFAULT NULL,
    contabaixa INT NOT NULL,
    conta_credito INT NOT NULL,
    bruto DECIMAL(16,2) NOT NULL,
    taxa DECIMAL(16,2) NOT NULL,
    liquido DECIMAL(16,2) NOT NULL,
    estado VARCHAR(24) NOT NULL DEFAULT 'PREPARADA',
    qtcrcontador BIGINT DEFAULT NULL,
    movcontador BIGINT DEFAULT NULL,
    taxa_id BIGINT UNSIGNED DEFAULT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME DEFAULT NULL,
    UNIQUE KEY titulo (empresa_id,CRCONTADOR),
    UNIQUE KEY recebivel (empresa_id,recebimento_id),
    UNIQUE KEY baixa (empresa_id,qtcrcontador),
    UNIQUE KEY movimento (empresa_id,movcontador),
    KEY pendentes (empresa_id,estado,data_prevista),
    FOREIGN KEY (taxa_id) REFERENCES armazem_quitacao_taxas(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS armazem_quitacao_eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quitacao_id BIGINT UNSIGNED NOT NULL,
    tipo VARCHAR(40) NOT NULL,
    detalhes TEXT NOT NULL,
    criado_em TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (quitacao_id) REFERENCES armazem_quitacao_recebimentos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS armazem_quitacao_agenda (
    empresa_id INT PRIMARY KEY,
    ativa CHAR(1) NOT NULL DEFAULT 'N',
    versao INT UNSIGNED NOT NULL DEFAULT 0,
    ultimo_inicio DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO armazem_quitacao_agenda (empresa_id) VALUES (1)
ON DUPLICATE KEY UPDATE empresa_id=empresa_id;

CREATE TABLE IF NOT EXISTS armazem_quitacao_historico (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    usuario_id INT DEFAULT NULL,
    inicio DATETIME NOT NULL,
    fim DATETIME DEFAULT NULL,
    evento VARCHAR(24) NOT NULL,
    preparadas INT UNSIGNED DEFAULT NULL,
    elegiveis INT UNSIGNED DEFAULT NULL,
    bruto DECIMAL(18,2) DEFAULT NULL,
    taxas DECIMAL(18,2) DEFAULT NULL,
    liquido DECIMAL(18,2) DEFAULT NULL,
    KEY agenda (empresa_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- MariaDB: atualizar também instalações de homologação anteriores ao piloto.
ALTER TABLE armazem_quitacao_historico
    ADD COLUMN IF NOT EXISTS elegiveis INT UNSIGNED DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS bruto DECIMAL(18,2) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS taxas DECIMAL(18,2) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS liquido DECIMAL(18,2) DEFAULT NULL;
