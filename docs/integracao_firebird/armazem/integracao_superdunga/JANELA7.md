# Completa de sete dias: SRVARM, empresa 1

A tarefa independente trabalha em UTC-03:00, de hoje menos seis dias (inclusive)
ate amanha (exclusive). A selecao e a conferencia usam o mesmo janela7.json:
data do documento ou lancamento, ou alteracao recente por REGSTAMP. Nos itens
tambem vale a data do documento pai. CP004 usa DTBAIXA ou DTPAG.
REP001 e FUNC001 nao possuem foto de exclusoes na completa. O estoque e o
saldo atual geral da mesma rotina de fechamento, nao um saldo historico.

## Implantacao

1. Publicar em modulos/tesouraria os dois receptores atualizados
   (receber_firebird.php, receber_ids_bnc001.php), janela7.json e por ultimo
   receber_janela7.php. A autenticacao usa RSA SHA256. Nunca transferir a chave privada.
2. No SRVARM copiar completa_7dias.py, instalar_7dias.ps1 e janela7.json
   para C:\integracao_superdunga. Manter a API local, seus modulos e o
   sincronizar_estoque_calculado.py ja instalados.
3. Executar instalar_7dias.ps1 sem parametros. O instalador cria ou abre a chave
   pessoal nao exportavel SuperDunga-J7-E1 e informa o modulo publico RSA de
   2048 bits com expoente 65537. Validar as contagens em logs\janela7.log.
   Converter a chave publica conferida em SubjectPublicKeyInfo PEM e provisionar
   em SD_J7_PUBLIC ou modulos/tesouraria/janela7-publica.pem na hospedagem.
   A simulacao sem parametros nao transmite dados nem agenda a rotina.
4. Somente apos validacao executar instalar_7dias.ps1 -Ativar.
   Tarefa interativa (usuario logado), sem janela, a cada 5 minutos, minutos
   02/07/12/...; nao executa imediatamente. Nao substitui as tarefas existentes.
   Para suspender, desabilitar somente SuperDunga - Completa 7 dias Armazem E1.

## Operacao

O agendador ignora instancias sobrepostas da nova tarefa; ha tambem lock local.
Antes de cada tabela e do estoque a rotina verifica processos antigos e cede
a vez se estiverem ativos. Nao impede que um processo antigo comece depois
dessa verificacao. Fotos vazias nao autorizam exclusao; a carga geral continua
necessaria. Erro interrompe o ciclo sem desfazer tabelas anteriores. Conferir
duracao e conclusao no log local, inclusive se houver adiamentos recorrentes.
A rotina nao executa enviar_conciliados.py nem o IVB.
