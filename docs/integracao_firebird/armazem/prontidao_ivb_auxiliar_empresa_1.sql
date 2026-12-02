-- Firebird auxiliar (4.0). Aplicar somente no auxiliar do Armazem.
-- Nao concede acesso a tabelas de negocio.
CREATE ROLE SD_IVB_AUXILIAR_RO SET SYSTEM PRIVILEGES TO IGNORE_DB_TRIGGERS;
GRANT DEFAULT SD_IVB_AUXILIAR_RO TO USER SD_IVB_AUX_RO;
COMMIT;
