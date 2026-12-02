# Execucao manual de cadastros

A fila desta rotina nao consome a fila de documentos. Para abrir um lote, o operador
gera a previa na secao Cadastros e clica em Executar cadastros. A consulta periodica
dos agentes apenas retira etapas de lotes manuais existentes; nao cria lotes.
Um indice unico reserva a empresa enquanto o lote estiver em andamento. A mesma
previa nao pode ser executada duas vezes. O principal confere as chaves e o REGSTAMP
da previa antes da escrita. Se a origem mudou, gere outra previa.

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
   integrador de cadastros concorrente. Nao ha agendamento para cadastros.

O auxiliar confirma seu commit antes de o principal marcar os registros. Recibos
identicos sao idempotentes. Uma escrita retirada nunca e reenviada automaticamente.
Se um agente parar entre a retirada e o recibo, o trabalho continua reservado;
conferir o banco, os logs do agente e a tabela de eventos antes de qualquer
intervencao. A tela apresenta os ultimos 100 trabalhos; o banco preserva os
anteriores. Dados de escrita sao descartados quando o lote termina.

Lotes automaticos antigos permanecem no historico. Se ainda houver um deles
ativo, os agentes nao retiram outra etapa dele; um recibo de etapa ja entregue
pode ser confirmado. Antes de liberar uma reserva antiga, confira o historico
e os dois bancos. A mudanca nao cancela nem reenvia lotes existentes.

## Transporte e recuperacao de confirmacoes

Aplicar primeiro a migracao aditiva de `ivb_cadastros_partes` do SQL acima e
publicar o receptor antes de atualizar os agentes. Nada disso reabre lotes.
Nunca reiniciar o agente antigo com um recibo
ainda somente em memoria para tentar recuperar um lote.

Cada POST do agente de cadastros tem no maximo 750 KiB de JSON serializado.
O plano grande segue em partes numeradas com o mesmo lote, tamanho e SHA-256;
repetir uma parte identica nao a duplica. O auxiliar so pode retirar o plano
depois de confirmar o conjunto completo. Os fragmentos sao excluidos na mesma
transacao que avanca a etapa. Respostas perdidas de aplicar/marcar repetem
somente o recibo, nunca a gravacao. Manter o limite da hospedagem.

O agente novo salva o recibo e o progresso protegidos por DPAPI do usuario
do servico, em `%LOCALAPPDATA%\SuperDunga-IVB-Cadastros` (a pasta base pode
ser configurada em `IVB_CAD_ESTADO`; usar pasta privada). Na inicializacao,
resolve a confirmacao pendente antes de retirar trabalho novo. Se houver uma
queda entre o commit Firebird e a criacao do recibo local, a retirada continua
reservada e exige conferencia manual; o agente nao repete o commit.

Timeouts, falhas transitorias de conexao e HTTP 500/502/503/504 permitem ate
quatro tentativas por mensagem (intervalos de 5, 10 e 20 s). Em outros erros,
inclusive redirecionamento, 4xx e resposta JSON invalida, a confirmacao para.
O arquivo `confirmacao-E<empresa>-<lado>.bloqueada` contem apenas o alerta.
Quando o canal permite, um unico aviso curto e registrado no historico sem
avancar a etapa. Antes de remover a trava, confirmar causa e estado do lote;
preservar o arquivo DPAPI e a identidade do servico. Nao acionar Executar,
nao mudar a etapa no banco e nao registrar corpo, token ou dados cadastrais.

Para testar o transporte nos backups, definir `IVB_TEST_FBK_DIR` com os dois
arquivos locais `ESTOQUE-principal.fbk` e `ESTOQUE-auxiliar.fbk`, e usar
`python -B -m unittest -v test_cadastros_partes_firebird_ivb` na pasta do
agente. O teste requer Firebird embedded (`IVB_FIREBIRD_TEST_DLL` e gbak ao
lado da DLL), fdb, PHP com SQLite e OpenSSL. Restaura em arquivos temporarios
novos; o painel de ensaio escuta somente em loopback. Nunca usar um DSN
remoto neste ensaio. Um teste omitido nao libera publicacao.

No piloto E1, distribuir `atualizar_agente_confirmacao_e1.ps1` junto com
`agente_cadastros_periodico.py` fora da raiz publica. O atualizador exige
uma versao conhecida, verifica o hash e substitui apenas o arquivo em disco,
com backup. Nao altera credenciais, fila, inicio do servico nem processo
em execucao. A versao em memoria so muda na proxima inicializacao segura.
