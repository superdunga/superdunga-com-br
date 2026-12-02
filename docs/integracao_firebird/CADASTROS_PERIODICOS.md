# Execucao exclusiva de cadastros

A fila desta rotina nao consome a fila de documentos. O agente do principal consulta
o painel a cada 15 segundos. Com o automatico habilitado, o painel abre no maximo
um trabalho por janela UTC de 30 minutos, sem depender de navegador ou cron.
Um indice unico reserva a empresa enquanto um dos modos estiver em andamento.
O manual usa a ultima previa do operador e verifica chaves e REGSTAMP antes da escrita.
Se a origem mudou, gere outra previa. As tabelas sem marcador de alteracao
nao sao elegiveis para repeticao automatica.

## Ativacao por empresa

1. Aplicar a migracao MySQL `scripts/ivb_cadastros_execucoes.sql` no banco master.
2. Atualizar o coletor de previa para a versao que retorna REGSTAMP e gerar uma nova
   previa. Conferir leitura nas tabelas habilitadas com a conta restrita.
3. Em cada servidor instalar o pacote Python da integracao e executar
   `agente_cadastros_periodico.py` como servico supervisionado. Configurar em
   ambiente privado: `IVB_CAD_EMPRESA`, `IVB_CAD_LADO` (principal ou auxiliar),
   `IVB_CAD_MAPA` (mapa homologado), `IVB_CAD_URL` (HTTPS terminado em
   /ivb_cadastros_executor.php), `IVB_CAD_TOKEN` exclusivo do lado,
   `IVB_CAD_DSN`, `IVB_CAD_CAMINHO`, `IVB_CAD_IDENTIDADE` (fingerprint
   homologado), `IVB_CAD_USUARIO` e `IVB_CAD_SENHA` da role restrita.
   No principal configurar tambem `IVB_CAD_USUARIO_LEITURA` e
   `IVB_CAD_SENHA_LEITURA`. Nao usar SYSDBA nem credenciais de vendas.
4. Na hospedagem configurar os verificadores privados dos tokens de producao
   de cada lado e `IVB_E<empresa>_CADASTROS_EXECUCAO=S`. Validar primeiro em
   copias dos bancos, inclusive simulando perda do recibo, e nao usar outro
   integrador de cadastros concorrente. Para habilitar a agenda exclusiva
   usar `IVB_E<empresa>_CADASTROS_AUTO=S`. Isto nao altera IntegraAuto de vendas.

O auxiliar confirma seu commit antes de o principal marcar os registros. Recibos
identicos sao idempotentes. Uma escrita retirada nunca e reenviada automaticamente.
Se um agente parar entre a retirada e o recibo, o trabalho continua reservado;
conferir o banco, os logs do agente e a tabela de eventos antes de qualquer
intervencao. A tela apresenta os ultimos 100 trabalhos; o banco preserva os
anteriores. Dados de escrita sao descartados quando o lote termina.
