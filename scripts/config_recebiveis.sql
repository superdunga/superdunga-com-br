-- Migracao unica MySQL/MariaDB. Requer containterm e contabaixa INT NULL nos recebimentos.
-- Executar somente na instalacao. Nao modifica recebimentos existentes.
CREATE TABLE IF NOT EXISTS armazem_conciliacao_config_contas (
    empresa_id INT NOT NULL,
    origem VARCHAR(30) COLLATE utf8mb4_unicode_ci NOT NULL,
    CMCONTADOR INT NOT NULL,
    containterm INT NULL,
    contabaixa INT NOT NULL,
    versao INT NOT NULL DEFAULT 1,
    PRIMARY KEY (empresa_id, origem, CMCONTADOR)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS armazem_conciliacao_config_historico (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    empresa_id INT NOT NULL,
    origem VARCHAR(30) NOT NULL,
    CMCONTADOR INT NOT NULL,
    usuario_id INT NOT NULL,
    alterado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    inter_anterior INT NULL,
    baixa_anterior INT NULL,
    containterm INT NULL,
    contabaixa INT NOT NULL,
    aplicar_abertos TINYINT NOT NULL,
    atualizados INT NOT NULL,
    KEY empresa_historico (empresa_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- cmcontasemp1.xlsx: conta intermediaria e destino liquido. PIX direto sem intermediaria.
INSERT INTO armazem_conciliacao_config_contas
(empresa_id,origem,CMCONTADOR,containterm,contabaixa) VALUES
(1,'ALELO_EDI_COMERCIAL',15,33,30),
(1,'BB_PIX_COMERCIAL',12,33,30),
(1,'BB_PIX_OUTROS',7,12,29),
(1,'CIELO_API_COMERCIAL',2,33,30),
(1,'CIELO_API_COMERCIAL',3,33,30),
(1,'CIELO_API_COMERCIAL',12,33,30),
(1,'CIELO_API_OUTROS',6,12,29),
(1,'CIELO_API_OUTROS',7,12,29),
(1,'CIELO_API_OUTROS',14,12,29),
(1,'PAGSEGURO_PIX',7,NULL,15),
(1,'SIPAG_PIX_COMERCIAL',12,NULL,22),
(1,'SIPAG_PIX_OUTROS',7,NULL,18),
(1,'SIPAG_POS_COMERCIAL',2,33,22),
(1,'SIPAG_POS_COMERCIAL',3,33,22),
(1,'SIPAG_POS_OUTROS',6,12,18),
(1,'SIPAG_POS_OUTROS',14,12,18),
(1,'TICKET_COMERCIAL',15,33,30),
(1,'VR_COMERCIAL',15,33,30)
ON DUPLICATE KEY UPDATE versao=versao;

-- Uma unica consulta pela chave; nao substitui contas informadas explicitamente.
DELIMITER //
CREATE TRIGGER sd_recebimentos_contas_bi BEFORE INSERT ON armazem_conciliacao_recebimentos
FOR EACH ROW
BEGIN
    DECLARE v_inter INT DEFAULT NULL;
    DECLARE v_baixa INT DEFAULT NULL;
    IF NEW.containterm IS NULL AND NEW.contabaixa IS NULL AND NEW.CMCONTADOR IS NOT NULL THEN
        SELECT MAX(containterm), MAX(contabaixa) INTO v_inter, v_baixa
        FROM armazem_conciliacao_config_contas
        WHERE empresa_id=NEW.empresa_id AND CMCONTADOR=NEW.CMCONTADOR
          AND origem=CONVERT(NEW.origem USING utf8mb4) COLLATE utf8mb4_unicode_ci;
        SET NEW.containterm=v_inter, NEW.contabaixa=v_baixa;
    END IF;
END//
DELIMITER ;
