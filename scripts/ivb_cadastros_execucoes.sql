CREATE TABLE IF NOT EXISTS ivb_cadastros_execucoes (
  id CHAR(32) NOT NULL PRIMARY KEY,
  empresa INT NOT NULL,
  chave VARCHAR(80) NOT NULL,
  ativo TINYINT NULL,
  modo VARCHAR(12) NOT NULL,
  operador INT NULL,
  etapa VARCHAR(24) NOT NULL,
  contexto LONGTEXT NULL,
  plano LONGTEXT NULL,
  assinatura CHAR(64) NULL,
  quantidade INT NOT NULL DEFAULT 0,
  tabelas TEXT NULL,
  inicio DATETIME NOT NULL,
  alterado DATETIME NOT NULL,
  detalhe VARCHAR(160) NOT NULL DEFAULT '',
  UNIQUE KEY unica_requisicao (empresa,chave),
  UNIQUE KEY uma_execucao (empresa,ativo),
  KEY historico_empresa (empresa,inicio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ivb_cadastros_partes (
  empresa INT NOT NULL,
  lote CHAR(32) NOT NULL,
  indice INT NOT NULL,
  assinatura CHAR(64) NOT NULL,
  tamanho INT NOT NULL,
  partes INT NOT NULL,
  trecho MEDIUMBLOB NOT NULL,
  PRIMARY KEY (empresa,lote,indice)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ivb_cadastros_eventos (
  seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  empresa INT NOT NULL,
  lote CHAR(32) NOT NULL,
  evento VARCHAR(32) NOT NULL,
  recibo CHAR(64) NULL,
  em DATETIME NOT NULL,
  KEY por_lote (empresa,lote,seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
