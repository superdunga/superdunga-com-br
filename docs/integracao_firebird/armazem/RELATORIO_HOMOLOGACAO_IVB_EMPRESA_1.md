# Homologacao do fluxo IVB: empresa 1

Execucao em duas copias descartaveis com o esquema e os gatilhos do
Armazem. Dados ficticios, lote datado de 30/11/2026. Nenhuma conexao
com o Firebird de producao e nenhuma alteracao de agendamento.

| Etapa | Resultado observado na copia |
| --- | --- |
| Cadastros | 1 produto atualizado e 1 fornecedor incluido. |
| Compras e CT-e | 2 compras (revenda e consumo) e 1 CT-e importados. O estoque do produto passou de 0,25 para 1,50 antes da previa de vendas. |
| Financeiro das entradas | 3 titulos em CP001, somando R$ 295,00, e 3 movimentos em BNC001, somando R$ 75,00. |
| Venda 200 | Apta apos a entrada de estoque e integrada na confirmacao. O saldo passou de 1,50 para 0,50. Origem marcada como importada. |
| Venda 201 | Pendente por saldo insuficiente: 0,50 disponivel para 2 necessarias. Nao foi gravada no auxiliar nem marcada no principal. |
| Documentos diretos | A compra 77 e a venda 90 ja estavam no auxiliar. O teste conferiu a preservacao da quantidade e do documento da compra e da chave fiscal da venda. |

A confirmacao repetida retornou o mesmo resultado. Uma nova execucao
manual e outra automatica, com os mesmos dados, nao criaram documentos
ou movimentos financeiros, nao baixaram estoque novamente e mantiveram
somente a venda 201 pendente.

Teste reproduzivel:
`test_carga_ivb_esquema_armazem.CargaIvbEsquemaArmazemTest.test_lote_completo_empresa_1_preserva_documentos_diretos_e_nao_duplica`.

Esta rodada valida o executor e seus dados na copia. Nao substitui a
homologacao com um par de copias isoladas dos bancos com dados reais da
empresa 1, nem valida a abertura automatica da tela de divergencias a
partir do agendamento em producao.

## Segunda rodada: dados reais em copias isoladas

Backups do Armazem de 01/12/2026, restaurados em um novo par de arquivos
temporarios no servidor. Vendas selecionadas de 30/11 a 01/12/2026.
Sem conexao com os bancos de producao durante a execucao.

| Etapa | Resultado |
| --- | --- |
| Cadastros | 286 registros gravados. |
| Entradas | Compras 8131 a 8137; 31 linhas novas em EST006. Nenhum CT-e processado neste lote. |
| Financeiro das entradas | 8 titulos em CP001, somando R$ 3.607,17. Nenhum movimento novo em BNC001. |
| Vendas | 12 integradas (22 itens em EST008); 33 pendentes por saldo insuficiente. Nenhuma linha nova em CR001 ou BNC001 nesta etapa. |
| Reexecucao manual | Nenhum registro novo e nenhum saldo medido alterado. As 33 vendas continuaram pendentes. |
| Documentos existentes | As assinaturas dos campos auditados nas compras existentes e nas vendas diretas do auxiliar permaneceram iguais. |

O relatorio completo ficou em Downloads no servidor Armazem:
`ivb_fluxo_real_empresa1_20261201-113603.json`. O card de divergencias
exibiu as 33 vendas em uma tela local somente de leitura, a partir de
uma exportacao de teste. O filtro isolou a venda 126124. O encaminhamento
automatico do resultado da execucao para o card nao foi testado.

## Validacao do card no Armazem

Em 01/12/2026, o executor foi reexecutado no Armazem sobre o mesmo par
de copias restauradas. Nao houve novas marcacoes na origem, gravacoes
de documentos ou alteracoes nos saldos medidos. O executor gerou
`divergencias-web.json` na pasta das copias, sem upload.

O servidor PHP temporario, restrito a `127.0.0.1` e a leitura, respondeu
HTTP 200. O HTML do card continha os mesmos 33 IDs do relatorio. O
executor consultou 1.712 produtos com saldo e encontrou uma sugestao
para cada uma das 33 vendas. Nenhuma sugestao foi aplicada neste teste.

Evidencia da reexecucao: `ivb_card_real_empresa1_20261201-115108.json`,
em Downloads no Armazem. O servidor temporario foi encerrado. Nenhum
servico, cron ou Firebird de producao foi alterado.

## Validacao da fila HTTPS no Armazem

Em 01/12/2026, o agente de execucao recebeu, via HTTPS com certificado
verificado, um pedido de preparacao do lote sobre as mesmas copias.
A fila e o servidor PHP eram temporarios e restritos a loopback. O
resultado retornou HTTP 200 com os mesmos 33 IDs pendentes por saldo
insuficiente, nenhuma venda apta e nenhuma entrada nova. Um pedido de
confirmacao foi rejeitado com HTTP 409, como esperado para esse lote.
Nao ficaram processos temporarios em execucao.

Evidencia: `ivb_https_real_empresa1_20261201-121328.json`, em Downloads
no Armazem. Separadamente, no navegador local, a aba Vendas foi testada
com um lote misto e um lote sem aptas: a confirmacao so foi habilitada
para o lote misto, e o resultado permaneceu visivel apos recarregar.
Nessa rodada, o painel HTTPS ainda nao oferecia a escolha de
substitutos; essa etapa foi validada na rodada seguinte.

## Validacao das substituicoes reais por HTTPS

Em 01/12/2026, no Armazem, a fila HTTPS partiu das mesmas 33 vendas
pendentes nas copias reais. Foram enviadas duas escolhas ao agente:

| Venda | Escolha | Produto original | Substituto | Saldo antes e depois |
| --- | --- | --- | --- | --- |
| 126034 | Sugestao do IVB | 001216 | 003702 | 261,17 |
| 126045 | Manual, diferente da sugestao | 001268 | 000475 | 447,14 |

O agente retornou 2 vendas aptas e 31 pendentes. A previa anterior nao
podia mais ser confirmada. Nenhuma confirmacao foi solicitada.
A comparacao direta no Firebird mostrou as mesmas contagens nas tabelas
auditadas, os mesmos marcadores das 33 vendas no principal e o mesmo
estoque dos dois substitutos. Os processos temporarios foram encerrados.
Evidencia: `ivb_https_trocas_empresa1_20261201-122403.json`, em Downloads
no Armazem. Nenhuma alteracao em producao, servicos ou crons.

## Confirmacao e reenvio das substituicoes reais

Em 01/12/2026, o mesmo lote foi revalidado em um novo par descartavel
de copias. O pedido HTTPS confirmou somente as vendas 126034 e 126045.

| Venda de origem | Venda no auxiliar de teste | Substituto | Saldo antes e depois |
| --- | --- | --- | --- |
| 126034 | 13386 | 003702 | 261,17 para 260,17 |
| 126045 | 13387 | 000475 | 447,14 para 446,14 |

Somente essas duas vendas foram marcadas como importadas na copia do
principal. No auxiliar foram gravados dois cabecalhos em EST007 e dois
itens em EST008. FINANCGERADO ficou N, sem emissao de NFC-e nem novos
registros em CR001 ou BNC001. As outras 31 vendas permaneceram pendentes.

O reenvio do mesmo identificador devolveu o resultado anterior. Uma
nova preparacao encontrou apenas as 31 pendentes. Nenhuma das duas
repeticoes gerou registros novos ou outra baixa de estoque.
Evidencia: `ivb_https_confirmacao_empresa1_20261201-122819.json`,
em Downloads no Armazem. Nenhum processo de teste ficou ativo.
