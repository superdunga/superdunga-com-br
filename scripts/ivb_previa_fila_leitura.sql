-- Pilot only: opt in without replacing or resetting an in-flight preview.
CREATE TABLE IF NOT EXISTS ivb_previa_fila_leitura (
    empresa_id INT NOT NULL PRIMARY KEY,
    situacao VARCHAR(16) NOT NULL DEFAULT 'livre',
    estado LONGBLOB NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO ivb_previa_fila_leitura (empresa_id) VALUES (1)
ON DUPLICATE KEY UPDATE empresa_id=empresa_id;
CREATE TABLE IF NOT EXISTS ivb_previa_ultima_leitura (
    empresa_id INT NOT NULL,
    usuario_id INT NOT NULL,
    pedido_id CHAR(32) NOT NULL,
    gerada_unix BIGINT NOT NULL,
    resultado LONGBLOB NOT NULL,
    PRIMARY KEY (empresa_id,usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
