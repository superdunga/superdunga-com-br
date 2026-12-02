# Plano de ativacao controlada do IVB: empresa 1

## Ponto de partida

Homologacao com dados reais: 286 cadastros gravados, 7 compras, 12 vendas
integradas e 33 pendencias de estoque. O card recebeu as 33 pendencias sem
upload. A reexecucao nao duplicou documentos nem alterou o estoque medido.
O lote real nao continha CT-e pendente; CT-e foi exercitado em teste com
dados ficticios.

O executor de homologacao recusa arquivos fora das copias temporarias.
O card homologado roda em localhost. Nao remova essas travas para ativar
producao. O agente de previas instalado continua atendendo somente
previas. A fila e o agente de execucao por HTTPS foram testados localmente
e no Armazem com as copias reais, sem instalacao permanente ou publicacao.
A aba Vendas ja prepara lotes e confirma vendas aptas em homologacao.
A escolha remota de substitutos foi validada via HTTPS em homologacao
local e com as copias reais no Armazem. Em um novo par de copias, uma
sugestao do IVB e uma escolha manual foram confirmadas. O reenvio do
pedido e a nova preparacao nao duplicaram vendas ou baixas.
A gravacao em producao continua bloqueada.

## 1. Preparar sem gravar

A primeira parte esta implementada em `executor_ivb_armazem.py`:
identificacao e inventario de candidatos, sem codigo de gravacao.
As travas foram testadas em copias. A primeira conferencia nos bancos
do Armazem, com credenciais somente leitura, ainda depende de
autorizacao e configuracao privada.

- Manter um executor de producao separado, desabilitado por padrao e
  vinculado somente ao par principal/auxiliar do Armazem e a empresa 1.
  As conexoes ficam no servidor Armazem, fora do painel e do navegador.
- Integrar o executor ao SuperDunga por HTTPS autenticado, com fila de
  comandos, autorizacao de Master da empresa 1, escopo fixo de empresa e
  diario duravel. Nenhum DSN, SQL ou caminho de arquivo vem da interface.
  Separar os comandos de previa dos que autorizam gravacao.
- Registrar um identificador unico por lote e usar a mesma trava para
  disparo manual e automatico. Se a gravacao no auxiliar confirmar mas a
  marcacao no principal falhar, bloquear novo processamento e reconciliar
  pelo vinculo do documento antes de liberar uma nova tentativa.
- Validar a mesma fila, permissao, relatorio e recuperacao de falha com
  copias. Confirmar em modo leitura a identidade dos dois bancos, os
  parametros, a fila de pendentes e a versao do pacote a ser ativado.
  Registrar backups verificaveis e testar a restauracao em destino isolado.

## 2. Primeiro lote manual, em janela aprovada

- Aprovar antes a janela, os responsaveis, a data inicial das vendas e
  o escopo da fila de cadastros e entradas. A data inicial de vendas
  nao filtra cadastros, compras ou CT-e. Se a lista prevista exceder o
  escopo aprovado, nao executar.
- Manter o automatico do SuperDunga desligado. Pausar o IVB antigo na
  empresa 1 e confirmar que nao ha execucao dele em andamento. O IVB
  antigo e o novo nao podem escrever em paralelo.
- Executar uma previa final e depois apenas um lote manual autorizado:
  cadastros, compras/CT-e, saldo do auxiliar e vendas. Integrar vendas
  aptas; produto divergente fica para revisao no card, sem substituicao
  aplicada automaticamente. Revalidar saldo antes de confirmar a troca.
  Nao sobrescrever compras ou vendas diretas do auxiliar.
- Conferir documentos por chave e quantidade, valores de CP001 por
  nota, estoque e links de vendas nas duas pontas. Nesta etapa o IVB
  grava vendas em EST007/EST008 com FINANCGERADO=N; nao esperar CR001 ou
  BNC001 por esse comando. Conferir pendencias e fazer uma nova previa
  para confirmar que o lote ja integrado nao aparece para gravacao.
  Se houver CT-e real no lote, conferir seu financeiro; caso contrario,
  validar o primeiro CT-e real separadamente antes de automatizar esse fluxo.

## 3. Liberar a rotina a cada 30 minutos

Somente depois da aceitacao do lote manual. Habilitar a cadencia no
executor do Armazem, mantendo o disparo manual e a trava compartilhada.
Conferir pelo menos os dois primeiros ciclos: horario de inicio e fim,
resultado do lote, pendencias, ausencia de duplicidade e alerta em
falhas. Nao alterar os crons de outros modulos nem ativar outras empresas.

## Quando parar

Parar se houver banco inesperado, documento ambiguo, diferenca de
estoque ou financeiro, divergencia entre relatorio e card ou resultado
incerto entre os bancos. Desabilitar novos disparos, preservar o diario
e reconciliar os documentos ja gravados. Nao restaurar um backup por cima
da producao nem religar o IVB antigo antes da conferencia: a restauracao
pode apagar operacoes feitas depois do backup.

Este plano nao ativa gravacao, servico ou agendamento.
