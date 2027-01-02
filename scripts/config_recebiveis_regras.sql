-- Somente identificação. Cada revisão conserva a conta e os critérios da época.
CREATE TABLE IF NOT EXISTS armazem_conciliacao_config_regras (
    empresa_id INT NOT NULL,
    origem VARCHAR(30) NOT NULL,
    CMCONTADOR INT NOT NULL,
    revisao INT NOT NULL,
    contabaixa INT NOT NULL,
    criterio VARCHAR(20) NOT NULL,
    padroes TEXT NOT NULL,
    agrupamento VARCHAR(20) NOT NULL,
    minuto_min INT NOT NULL DEFAULT 0,
    minuto_max INT NOT NULL DEFAULT 0,
    ativa TINYINT NOT NULL DEFAULT 0,
    usuario_id INT NULL,
    alterado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (empresa_id,origem,CMCONTADOR,revisao)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Não inventar contas nem sobrescrever edições na reinstalação.
INSERT INTO armazem_conciliacao_config_regras
(empresa_id,origem,CMCONTADOR,revisao,contabaixa,criterio,padroes,agrupamento,minuto_min,minuto_max,ativa)
SELECT c.empresa_id,c.origem,c.CMCONTADOR,1,c.contabaixa,s.criterio,s.padroes,s.agrupamento,
    IF(s.criterio='pix_cnpj',5,0),IF(s.criterio='pix_cnpj',7,0),s.ativa
FROM armazem_conciliacao_config_contas c JOIN (
    SELECT 'CIELO_API_COMERCIAL' origem,2 cm,30 conta,'exato' criterio,'Cielo Vendas Crédito' padroes,'data' agrupamento,1 ativa
    UNION ALL SELECT 'CIELO_API_OUTROS',14,29,'exato','Cielo Vendas Crédito','data',1
    UNION ALL SELECT 'CIELO_API_COMERCIAL',3,30,'exato','Cielo Vendas Débito','bandeira',1
    UNION ALL SELECT 'CIELO_API_OUTROS',6,29,'exato','Cielo Vendas Débito','bandeira',1
    UNION ALL SELECT 'CIELO_API_COMERCIAL',12,30,'pix_cnpj','58742902000183','individual',1
    UNION ALL SELECT 'CIELO_API_OUTROS',7,29,'pix_cnpj','26732639000155','individual',1
    UNION ALL SELECT 'BB_PIX_OUTROS',7,29,'documento','','individual',1
    UNION ALL SELECT 'BB_PIX_COMERCIAL',12,30,'documento','','individual',1
    UNION ALL SELECT 'ALELO_EDI_COMERCIAL',15,30,'contem','ALELO S.A.','data',1
    UNION ALL SELECT 'PAGSEGURO_PIX',7,15,'inicio','Pix recebido','individual',1
    UNION ALL SELECT 'SIPAG_PIX_OUTROS',7,18,'inicio',CONCAT('PIX RECEBIDO',CHAR(10),'TRANSF.RECEBIDA - PIX'),'individual',1
    UNION ALL SELECT 'SIPAG_PIX_COMERCIAL',12,22,'inicio',CONCAT('PIX RECEBIDO',CHAR(10),'TRANSF.RECEBIDA - PIX'),'individual',1
    UNION ALL SELECT 'SIPAG_POS_OUTROS',14,18,'exato',CONCAT_WS(CHAR(10),'CR COMPRAS VISA','CR COMPRAS MASTERCARD','CR COMPRAS CRE OUTRAS BANDEIRAS','CR COMPRAS CABAL CRÉDITO'),'bandeira',0
    UNION ALL SELECT 'SIPAG_POS_COMERCIAL',2,22,'exato',CONCAT_WS(CHAR(10),'CR COMPRAS VISA','CR COMPRAS MASTERCARD','CR COMPRAS CRE OUTRAS BANDEIRAS','CR COMPRAS CABAL CRÉDITO'),'bandeira',0
    UNION ALL SELECT 'SIPAG_POS_OUTROS',6,18,'exato',CONCAT_WS(CHAR(10),'CR COMPRAS VISA ELECTRON','CR COMPRAS MAESTRO','CR COMPRAS DEB OUTRAS BANDEIRAS','CR COMPRAS CABAL DÉBITO'),'bandeira',0
    UNION ALL SELECT 'SIPAG_POS_COMERCIAL',3,22,'exato',CONCAT_WS(CHAR(10),'CR COMPRAS VISA ELECTRON','CR COMPRAS MAESTRO','CR COMPRAS DEB OUTRAS BANDEIRAS','CR COMPRAS CABAL DÉBITO'),'bandeira',0
    UNION ALL SELECT 'TICKET_COMERCIAL',15,30,'contem','','data',0
    UNION ALL SELECT 'VR_COMERCIAL',15,30,'contem','','data',0
    UNION ALL SELECT 'PLUXEE_COMERCIAL',15,30,'contem','','data',0
) s ON CONVERT(s.origem USING utf8mb4) COLLATE utf8mb4_unicode_ci=c.origem AND s.cm=c.CMCONTADOR AND s.conta=c.contabaixa
WHERE c.empresa_id=1
ON DUPLICATE KEY UPDATE revisao=revisao;
