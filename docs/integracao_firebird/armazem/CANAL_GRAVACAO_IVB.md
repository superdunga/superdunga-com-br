# Canal HTTPS do lote manual da empresa 1

Estado: implementado e testavel localmente; nao publicar nem habilitar ainda.
O canal nao substitui os endpoints de previa nem de homologacao.

- A fila fica em diretorio privado e exige HTTPS e dois tokens diferentes,
  com seus hashes SHA-256 no servidor. O endpoint nao abre lotes: somente
  entrega uma etapa e recebe seu comprovante.
- O auxiliar recebe a referencia do plano aprovado, nunca SQL pela rede.
  O agente confere o SHA-256 do plano local e registra a tentativa antes de
  chamar o executor. O principal recebe a etapa de marcacao somente depois
  da confirmacao do auxiliar.
- Cada agente conserva seu comprovante localmente. Uma resposta HTTPS
  perdida permite reenviar o comprovante, nao repetir a gravacao. Se a
  execucao parar sem comprovante, nao reexecute nem apague os diarios:
  confira o banco de destino, os vinculos e as marcacoes da origem.
- A fila permite apenas empresa 1, modo manual, e bloqueia novos pedidos
  enquanto houver uma etapa inconclusiva.
- A fase de cadastros tem adaptadores de Firebird com roles separadas.
  As contas nao recebem acesso direto as tabelas. As views da empresa 1
  tem gatilhos proprios com operacoes fixas; os gatilhos originais ficam
  ativos. A marcacao exige o mesmo REGSTAMP coletado na origem antes do lote.
- O painel local consulta a fila e tem disparo manual desabilitado por padrao.
  Quando habilitado, exige HTTPS, sessao Master da empresa 1, CSRF,
  `IntegraAuto=N` salvo e aprovacao privada valida para o operador. Cada
  clique enfileira uma etapa; a proxima exige a confirmacao da anterior.
- O adaptador de documentos inclui compras, CT-e e vendas em views
  restritas a empresa 1, sem UPDATE ou DELETE no auxiliar. Revalida
  vinculos, duplicidade e saldo de vendas. Itens cancelados e documentos
  ja existentes retornam para conferencia nesta versao.
- Os numeros do auxiliar sao atribuidos dentro da transacao que grava,
  com reserva PROTECTED WRITE e NO WAIT. Itens e CP recebem os vinculos
  renumerados. BNC001 preserva NUMDOCORIGEM do principal, como no IVB.
  Em copias, o teste usa duas conexoes para conferir conflito antes
  e durante a reserva, sem duplicar nem substituir a entrada direta.
- O montador de entradas converte a previa detalhada de compras e CT-e
  em registros tipados com chaves da origem e REGSTAMP. Os numeros
  provisórios do plano apenas ligam cabecalho, itens e financeiro;
  nao sao usados como numeros finais no auxiliar.
- Para cadastros, use `plano_cadastros_manual_ivb.preparar` com a conexao de
  leitura do principal, o mapa completo do JAR (`--incluir-opcionais`) e os
  parametros salvos da empresa 1. `dados_para_agente` serializa o lote; use
  `contratos_config` nos adaptadores para restringir as tabelas ao mesmo config.
  Nao ha previa nem aprovacao por campo: o auxiliar executa `UPDATE OR INSERT`
  pela chave do importador, com todos os campos do JAR, inclusive os iguais.
  O `REGIMPORT = 'N'` seleciona os pendentes; BNC014 segue a excecao original
  (carga da empresa sem marcacao). Neste JAR, CP002 segue `ImportConhTransporte`.
  A assinatura protege o transporte do lote; nao e uma aprovacao de campos.

## Antes de liberar o primeiro lote

1. Ligar a coleta de cadastros ao disparo, com os parametros salvos, e manter
   o diario, as identidades dos bancos e a previa exigida para as vendas.
   O despacho do painel e o contrato do arquivo privado foram testados
   localmente; nao foram publicados.
2. Gerar e distribuir o plano de producao para os dois agentes a partir da
   coleta real. A reserva e a concorrencia com lancamentos diretos foram
   testadas em copias com dados de teste, nao com o conteudo do lote real.
   Persistir o mapa de numeros efetivos para o relatorio e testar alteracoes
   concorrentes de itens/financeiro na origem. Nao emprestar tokens da
   previa ou usar SYSDBA como conta de servico.
3. Repetir em copias usando os planos de uma previa real emitida pelo
   painel, incluindo multiplos documentos, financeiro, pendencias e
   interrupcao entre commit no auxiliar e marcacao na origem.
4. Conferir backups e a previa final. Nao abrir o IVB antigo durante a
   janela manual e nao habilitar o automatico para o primeiro lote.

### Vendas manuais em auxiliar exclusivo do IVB

No Armazem, o caixa grava vendas no principal. No auxiliar, apenas um IVB
pode estar em uso. O agente usa MAX(VENDACONTADOR) da empresa + 1, vincula
os itens ao numero efetivo e grava o lote em uma transacao sem reservar
tabelas do caixa. A chave primaria impede reaproveitar um numero ocupado;
um conflito interrompe o lote, sem sobrescrever ou renumerar as escondidas.
O principal so e marcado por chave e REGSTAMP depois do recibo do auxiliar.
Nao liberar este modo para um auxiliar que tambem recebe vendas de um PDV.
O parametro local bancos.auxiliar.vendas_so_ivb e booleano; fora do piloto
o padrao e falso. Compras e CT-e conservam suas reservas.

Na retomada de conflito anterior ao BEGIN, o agente declara ao painel apenas
o identificador comprovado pelo log local e pelo diario SQLite. O Master
mantem a aprovacao original. O agente reconfere as duas bases, os hashes por
venda e a assinatura integral do diario. A retomada e de uso unico; falha
durante INSERT, commit incerto ou marcacao parcial nao autoriza esta via.
