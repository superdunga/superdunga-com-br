# Quitação de recebíveis: homologação do Armazém

Escopo da versão 1.2.0: servidor principal, empresa 1, pares de origem e CM de
armazem_conciliacao_config_contas. Os exemplos do piloto CM 14 abaixo são históricos.
Sem transferências ou conciliação de extrato. Nenhum agente fiscal participa.

## Versão 1.2.0: contas configuradas

- A agenda é única por empresa. Os filtros são para consulta e não autorizam baixas.
  INDIVIDUAL continua restrito ao CR autorizado, inclusive na retirada das taxas.
  REAL abrange todas as configurações válidas, inclusive títulos antigos, nunca futuros.
  Conferir o modo antes de publicar: não implantar sobre uma agenda em REAL.
- O receptor e o agente devem ser atualizados juntos. O canal assinado exige empresa 1,
  versão 1.2.0 e escopo CONFIGURADAS. As versões anteriores só comunicam status.
  O CM do título deve coincidir na CR001, no recebível, na ordem e no movimento.
- Preservar o par de contas gravado no recebível. Somente se ambas estiverem
  nulas usar o par da configuração. Uma intermediária nula com baixa informada
  significa crédito direto. Revalidar na retirada, sem modificar o recebível.
- BB PIX chega como PAGO e com data de recebimento igual à prevista. O crédito do
  extrato não comprova a baixa do CR no LJ. Cielo PIX usa PAGO, SIPAG e PagSeguro
  PIX usam LIQUIDADA e SIPAG POS usa Transação Processada. Permanecem obrigatórios
  o vínculo individual, título aberto, saldo integral, data vencida ou de hoje
  e ausência de baixa, lançamento de origem, reserva ou desvínculo pendente.
- tests/quitacao_recebiveis.php cobre as 19 configurações no MariaDB isolado.
  SD_QUIT_PILOTO=1 testa na cópia descartável os CMs 14, 6 e 7 em três origens,
  com conferência dos movimentos pelo espelho.

## Fluxo

- A agenda prepara uma reserva por CRCONTADOR e recebível. A preparação não altera o saldo.
- quitacaoRetirar revalida o vínculo e os valores e registra ENVIANDO antes de entregar o comando. Não repetir em caso de timeout.
- quitacao_lj.gravar exige uma conexão dedicada à cópia SD_QUIT_*.fdb. Confere MON$DATABASE, data, chave, versão, conta e tipo. Usa bloqueios por registro sem espera. O identificador do usuário LJ é argumento obrigatório. O teste usa 6, não é uma configuração operacional.
- Por título: uma transação com CR001, CR003 e BNC001. SDQ:<id> identifica o lançamento em OBSBAIXA e HISTMOV. A taxa não reduz o crédito bruto.
- A agenda executa quitacaoConferirIncremental sobre o espelho antes de preparar outros títulos. Exige correspondência única dos três registros, não a resposta do agente. Se faltar evidência, mantém ENVIANDO. Nenhuma alteração nas cargas preexistentes.
- As parcelas de taxa já confirmadas são reservadas por origem, CM, data prevista e conta intermediária. Entradas tardias geram complemento. O gravador relê cada baixa antes da despesa tipo 147. A referência SDT:<id> identifica o movimento no espelho. Sem intermediária, não é gerada taxa nesta etapa.

## Teste local

Usar instância MariaDB descartável em 127.0.0.1:33791, sem acesso externo, e dependências do laboratório de integração. Definir SD_ARM_COPIA (arquivo offline), SD_FBCLIENT (biblioteca embarcada), SD_PHP (CLI com pdo_mysql). Executar python -B tests/test_quitacao_lj.py sem otimização. O teste duplica a cópia, usa as rotas Flask com conexão substituída, envia JSON ao receptor PHP local e remove seu banco de teste. Não usa os agendamentos ou os endereços da produção.

Ensaio de 29/12/2026: títulos 89441, 89463 e 89467 da cópia ARM.FDB. Vínculos de teste reproduzidos a partir da chave do LJ; origem, contas e taxas simuladas. Vencimento 24/12/2026. Duas entradas na conta 12 (14,03 e 32,86), uma na 29 (5,27). Despesa única 0,40 na 12. Testadas reversão por falha, duplicidade, versão antiga, data futura, taxa divergente e entrega incompleta dos espelhos.

## Piloto de prévia 24 horas

Empresa 1, CM 14, CIELO_API_OUTROS. O cron privado de exemplo usa */10 em
todas as horas e todos os dias. A agenda inicia pausada. Para instalar,
aplicar scripts/quitacao_recebiveis.sql no MariaDB, publicar o módulo e o
script privado, configurar o cron e ativar a prévia no painel Master.
No modo PREVIA, cada ciclo registra apenas o resumo no histórico,
com zero ordens. Não chama confirmação, preparação ou agente. As prévias
sucessivas podem incluir o mesmo título: não somar seus saldos entre ciclos.

CLI: php scripts/preparar-quitacoes.php --previa lê os espelhos em transação
somente leitura sem acionar o cron, o histórico ou a fila. Se fila_instalada
for false, a consulta não desconta reservas locais. A varredura geral agrupa
vínculos duplicados e documentos bancários uma vez; a reserva individual de
laboratório mantém a revalidação. Em 30/12/2026 as duas consultas de leitura
retornaram 222 títulos iguais, em 13 datas. Isso não comprova cron instalado.

## Comunicação autenticada em homologação

O agente do principal inicia as conexões. Não abrir portas de entrada no SRVARM.
O canal usa o formato JSON e a assinatura RSA/SHA-256 da janela de sete dias,
mas não compartilha suas chaves. Não instalar em produção.

- Servidor de teste: PHP 7.2 com OpenSSL e PDO MySQL, HTTPS ativo, ambiente
  `SD_QUIT_AMBIENTE=homologacao`, `SD_QUIT_E1_PUBLIC` contendo a chave pública PEM
  exclusiva. A rota rejeita bancos fora de `teste_quitacao_<12 hex>` e exige
  o esquema de `scripts/quitacao_recebiveis.sql`, incluindo a tabela de requisições.
- Cliente: `agente_quitacao.CanalQuitacao(base, ca=...)`, origem HTTPS de confiança
  sem caminho nem barra final. Valida certificado e nome, não segue redirecionamentos.
  O assinador padrão usa o contêiner Windows já existente
  `SuperDunga-Quitacao-Homologacao-E1` da conta executora (CSP 24, RSA >= 2048).
  Não cria chaves nem exporta a privada. O teste injeta um assinador OpenSSL temporário.
- `executar(con, arquivo, usuario)` valida a cópia local antes de consultar a fila.
  Cada POST para `modulos/tesouraria/quitacao_agente.php` leva assinatura em
  `X-SD-Quitacao`, empresa 1, canal versionado, relógio com tolerância de 90 s
  e nonce descartável. A resposta deve devolver o mesmo canal e nonce.
  `listar` retorna até 100 referências de cada tipo; `retirar` revalida cada ordem
  individualmente, com a agenda ativa, antes de passar para ENVIANDO.
- Não há confirmação de baixa por HTTP. Se a resposta se perder ou a escrita falhar,
  não repetir a retirada. Conferir os espelhos e a referência SDQ/SDT antes
  de qualquer intervenção. Uma falha interrompe o ciclo, sem desfazer as ordens já gravadas.

Ensaio de 30/12/2026: executar o teste acima com php-cgi.exe ao lado do PHP CLI,
Werkzeug e OpenSSL. O servidor TLS efêmero em loopback usa o PHP CGI para a fila;
o retorno segue pelo receptor incremental local. Testadas assinatura inválida,
chave incorreta, certificado não confiável, alteração do corpo, expiração,
repetição, pausa, outra empresa e caminho Firebird divergente. Confirmadas
três baixas individuais e uma despesa de 0,40 somente na cópia.

## Conflitos e alterações posteriores

No piloto E1, CM 14, CIELO_API_OUTROS, a ação assinada `conflito` só recebe
falhas previstas de ordens ENVIANDO. Não confirma baixas. A ordem fica em
CONFLITO ou a taxa em REVISAO. Sem resposta conclusiva, manter ENVIANDO;
nunca gerar outra ordem para contornar a pendência.

Na conferência dos espelhos, comparar vínculo, valores, datas, contas e
referências SDQ/SDT. REGSTAMP sinaliza alteração, não comprova estorno.
Para ESTORNADA, exigir CR001 integralmente reaberta, CR003 vinculada com
QTCRESTORNO positivo, sem outra baixa ativa, e crédito correspondente na
BNC001 explicitamente marcado como deletado. Ausência não basta. Reavaliar
após retornos parciais e sinalizar nova quitação depois do estorno.
Não liberar automaticamente a chave para nova baixa. Taxa compartilhada
afetada vai para revisão sem cancelar as demais baixas.

O Master consulta pendências no painel. Antes de intervir, conferir nos dois
sistemas o CR, o recebível e os movimentos vinculados. O bloqueio de desvínculo
considera o estado conhecido pelos espelhos, sujeito à latência da incremental.

Laboratório: disputa entre conexões Firebird na cópia, conflito autenticado,
continuidade das demais ordens no próximo ciclo. Alterações posteriores e
estorno em etapas simulados nos espelhos isolados, não na interface do LJ.

## Estorno individual solicitado no painel (laboratório ou modo financeiro autorizado)

Master, piloto ativo, ambiente homologacao e banco teste_quitacao_*.
Confirmar CR e justificar. Somente baixas automáticas confirmadas e, quando
aplicável, taxa já confirmada. Não há estorno parcial do próprio título.
ESTORNO_PEDIDO reserva também a despesa compartilhada até o retorno.
Ao retirar, revalidar e passar a ESTORNO_ENVIANDO. Divergência vai para
revisão. Nunca repetir automaticamente uma retirada de resultado incerto.

Na cópia SD_QUIT_*.fdb, sob bloqueio dos registros, conferir o REGSTAMP do título, chaves,
referências SDQ/SDT e composição. Em uma transação, reduzir a despesa 147
na data original (remover se última parte), remover o crédito e a baixa
CR003 e reabrir CR001. Sem conta intermediária não remover despesa avulsa.
Esse é o procedimento do agente em teste, não uma reprodução homologada
de todos os efeitos do comando de estorno da interface LJ.

Após commit, ação assinada gravado sinaliza as exclusões físicas nos
espelhos por chave e referência. ESTORNO_RETORNO aguarda a incremental
de CR001 e, se sobrou taxa, BNC001. Só então ESTORNADA_SD. Preservar IDs
nos eventos e liberar as chaves de movimento, pois o LJ usa MAX+1.
Não liberar o recebível para nova baixa automática.

### Recuperação após commit

Somente na cópia descartável, o ensaio instala SD_QUIT_RECIBOS com
armazem/integracao_superdunga/quitacao_recibos_lab.sql. O agente não executa
DDL. Sem a tabela, recusa a retirada do estorno. O identificador aleatório
da retirada acompanha o evento ESTORNO_ENVIANDO e o comprovante Firebird,
gravado na mesma transação financeira. Rollback não deixa comprovante.

Antes de buscar ordens, mesmo com a preparação pausada, o agente comunica
recibos pendentes por HTTPS assinado, sem manter transações durante a rede.
Só marca ENTREGUE quando o receptor devolve o mesmo identificador.
Cada tentativa usa nonce novo. Repetir um recibo aceito não reaplica
exclusões nem duplica eventos. A incremental ainda confirma os valores.
Baixas e despesas normais continuam usando SDQ/SDT, sem novo comando.
Sem prova de commit ou com referência conflitante, não reenviar a operação:
conferir manualmente antes de intervir. Não restaurar os bancos isoladamente.

SD_QUIT_ESTORNO=rede simula timeout antes da entrega e depois da aceitação,
reabre a conexão e recria o agente. Verifica um retorno por ordem, recusa
de recibo incorreto, repetição após a incremental e ausência de nova baixa
ou estorno na recuperação.

Teste isolado tests/test_quitacao_lj.py: SD_QUIT_ESTORNO=1 para os três
estornos e falha injetada; SD_QUIT_ESTORNO=divergencia para alteração
entre solicitação e retirada. Usar somente os bancos descartáveis do ensaio.

SD_QUIT_ESTORNO=atraso reproduz a entrega de versões antigas dos três títulos
e um snapshot CR003_ATIVOS do dia 24/12. Antes da proteção, os três voltavam
a QT e as baixas reapareciam; o novo crédito herdava a exclusão do anterior.
Com quitacao_espelho.php, os três continuam AB, nenhuma baixa antiga reaparece
e permanecem visíveis a nova CR003 e a nova BNC001 após outro reenvio.
No empate de segundos da BNC001, o valor anterior da taxa (0,40) comprovado
no evento não substituiu o valor ajustado (0,20).

Limites: teste com INSERT SQL usando MAX+1 na cópia, não com a interface LJ.
Na versão 1.1 a proteção também abrange o espelho E1 do piloto. Não simula reaproveitamento
durante o intervalo entre commit e aviso. A lista de ativos
sozinha não identifica a versão de uma chave. Validar esses casos antes de ativar.

## Ensaio do agente em rede privada

Em 30/12/2026 o SRVARM autenticou a consulta HTTPS de três pendências no
laboratório. Para o teste de gravação, `SD_QUIT_FLUXO=1` no ensaio acima usa
`tests/quitacao_fluxo.py`. Sem chave externa, o cliente roda em loopback.
Em rede, fornecer no processo de teste a chave pública descartável em
`SD_QUIT_LAB_PUBLICA`, o IP privado do laboratório em `SD_QUIT_LAB_IP` e
o IP do SRVARM em `SD_QUIT_LAB_ORIGEM`. Executar `tests/quitacao_rede.ps1`
com URL, impressão TLS e SHA-256 do pacote, na sessão que mantém a chave
temporária em memória. Não distribuir o ZIP: contém a cópia integral do banco.
O cliente usa Firebird embarcado, sem DSN remoto. O retorno usa as funções
de leitura por REGSTAMP e o receptor PHP isolado; não aciona o agendamento real.
Conferir o encerramento dos dois processos e a remoção dos temporários.

## Concorrência na cópia

READ COMMITTED, RECORD_VERSION, NO WAIT, sem reserva de tabela. A baixa
usa WITH LOCK no título da CR001 por empresa, contador e versão. Taxas e
estornos bloqueiam também as baixas CR003 e créditos BNC001 da composição
por chave primária. No estorno, bloquear a despesa antes do ajuste.
O canal HTTPS só é acionado fora da transação financeira.

SD_QUIT_DISPUTA=1 em tests/test_quitacao_lj.py exercita duas conexões
independentes na cópia. Testar nos dois sentidos: gravação em outros
registros das três tabelas e disputa do mesmo CR. Também disputa o contador
entre MAX+1 e INSERT na CR003 e na BNC001, e uma baixa vinculada à taxa.
Combinar com SD_QUIT_ESTORNO=atraso ou rede para disputar também a despesa.
SD_QUIT_CONFLITO=1 testa o reporte autenticado do título ocupado e a
continuidade de outros dois títulos no mesmo ciclo.

### Diagnóstico anterior à reserva compartilhada

O MAX+1 não reserva o próximo número. As PKs (EMPRESA, QTCRCONTADOR) e
(EMPRESA, MOVCONTADOR) impedem duplicação. Se o agente perder a corrida,
reverte a transação individual e comunica conflito. Se o LJ perder, seu
comportamento de espera ou repetição depende do cliente LJ. O teste SQL
não comprova esse comportamento nem substitui o teste da interface.

No ensaio inverso (testar_agente_primeiro), a segunda conexão NOWAIT
executou ST_QTCRLANC e ST_MOVBANCARIO na cópia enquanto os INSERTs do
agente estavam sem commit. Para outro título, o último contador visível + 1
coincidiu com o do agente nas duas tabelas. O Firebird recusou os dois
INSERTs com -803 (335544665). Após commit do agente e nova transação,
reconsultar cada procedure e usar o próximo número permitiu os INSERTs,
revertidos pelo teste. A nova tentativa foi do ensaio, não do executável LJ.
Antes de liberar concorrência em produção, verificar no cliente de teste
isolado se uma colisão é tratada sem perder ou duplicar a operação do caixa.

### Avaliação de faixa independente (cópia offline Armazém)

Empresa 1: CR003 com 80.405 linhas, QTCRCONTADOR de 1 a 80.732; BNC001
com 122.775 linhas, MOVCONTADOR de 1 a 123.668. Ambos T_CHAVEI (INTEGER).
Na mesma transação, após INSERT de teste em cada tabela, consultar
ST_QTCRLANC e ST_MOVBANCARIO e somar 1 ao retorno:

| Chave de teste | Próximo QTCR | Próximo MOV |
| --- | ---: | ---: |
| Antes | 80733 | 123669 |
| -1 | 80733 | 123669 |
| 1000000 | 1000001 | 1000001 |

Rollback e conferência dos valores iniciais entre cenários. A faixa alta
altera o MAX; reutilizar lacunas pode colidir com referências históricas.
Negativos foram aceitos pelo banco, mas não há histórico de uso nesta cópia.
quitacaoPrepararTaxas exige chaves positivas e conciliarExtratoComMovimento
recusa MOVCONTADOR não positivo. Não adotar sem validar o cliente LJ e
todos os consumidores. A alternativa preferível é um alocador atômico
comum aceito pelo fornecedor: sequência só do agente não coordena o MAX do LJ.

### Reserva compartilhada (apenas cópia descartável)

O ensaio instala `tests/quitacao_contadores_lab.py` antes de abrir a segunda conexão.
Exige as procedures originais conhecidas e arquivo de teste. Em Firebird 4 cria
SD_QUIT_E1_QTCR e SD_QUIT_E1_MOV iniciando no maior valor da respectiva tabela
da empresa 1 mais um. ST_QTCRLANC e ST_MOVBANCARIO reservam, para essa empresa,
um número por chamada e retornam o número menos um. O agente usa as mesmas
procedures e recusa a ausência da dependência da sequência. Nas demais empresas
permanece o SELECT MAX original. Não há reserva por tabela inteira durante a baixa.

Cada chamada consome um número, mesmo em consultas sem INSERT, rollback ou
estorno. Lacunas são esperadas. Não reinicializar sequências pelo MAX numa base em uso.
Com SD_QUIT_DISPUTA=1, duas conexões disputam 500 reservas por tabela e
intercalam INSERTs antes do commit nos dois sentidos. SD_QUIT_ESTORNO=atraso
verifica a não reutilização e ainda força a reutilização legada em separado.

O ensaio simula a chamada SQL do LJ; não testa o executável. A procedure deixa
de ser uma consulta passiva ao último ID: confirmar com o fornecedor e no
cliente que cada gravação usa uma única reserva, que não há consumidores que
esperam o último registro, que os usuários têm permissão e que nenhum escritor
calcula MAX+1 diretamente. A proteção não cobre escritores que ignoram o protocolo.
O instalador de teste não é uma migração de produção.

## Preparação da migração de contadores no principal (não aplicada)

O ensaio com a interface LJ no SRVARM, na cópia (3), registrou CR003/BNC001
82323/126000 para o agente (89441, rollback conferido) e 82324/126001 para o
LJ (89463, confirmado enquanto o agente mantinha a transação). Valida a tela
de baixa com títulos distintos, não todos os escritores do LJ.

Ferramenta privada: armazem/integracao_superdunga/migrar_contadores_e1.py
com quitacao_lj.py e fdb. Não agendar. Executar somente no SRVARM, Python
com a credencial SYSDBA fornecida por ISC_PASSWORD na sessão protegida,
sem gravá-la em arquivo ou log. Sem argumentos: diagnóstico somente leitura,
sem executar as procedures e sem consumir números. Validar caminho, versão,
fontes, permissões, dependências e valores. O diagnóstico não detecta SQL
dinâmico ou clientes externos: confirmar com o LJ o contrato dos demais
escritores e consultas antes de autorizar a janela. Não aplicar no Empório.

1. Manter painel em prévia e agente financeiro desligado. Exigir autorização
   para manutenção, backup com restauração validada, registro das definições
   e permissões originais, e plano de parada e retorno dos clientes e serviços.
2. Em janela exclusiva, após saída normal dos usuários e suspensão dos
   acessos ao banco, DBA coloca o banco em single-user. A ferramenta não
   derruba conexões, não muda modo e não reinicia processos.
3. Refazer diagnóstico. Ação instalar com --janela-aprovada-com-backup
   cria as sequências e altera as duas procedures no mesmo commit.
   Conferir o diagnóstico pós-commit antes de reabrir: reservado igual ao
   maior nas duas tabelas. Não chamar as procedures para conferir.
4. Se falhar após commit ou houver perda de conexão, manter a janela,
   diagnosticar novamente. Ação reverter com a mesma confirmação somente
   antes de qualquer consumo, ainda exclusivo. Restaura a lógica MAX anterior,
   não o formato binário legado. Após uso, interromper o piloto e investigar:
   nunca reiniciar sequências ou restaurar backup por cima de movimentos novos.
5. DBA retorna ao modo normal, retomada controlada dos acessos e conferência
   das cargas naturais. Não habilitar escrita financeira nesta etapa.

Teste: python -B tests/test_migrar_contadores_e1.py com SD_ARM_COPIA offline
e SD_FBCLIENT do Firebird 4 com gfix.exe na mesma pasta. Cria arquivo
descartável e usa modo exclusivo apenas nele.

## Infraestrutura E1 em prévia (versão 1.0.0)

Aplicar scripts/quitacao_agente_e1.sql antes da publicação do painel.
O receptor de produção só admite status assinado (RSA 3072/SHA256, canal
quitacao-srvarm-e1-v1, janela de 90 segundos e nonce único). Não responde
com ordens. O painel Master indica atraso após 15 minutos sem contato.

No diretório armazem/integracao_superdunga, empacotar na raiz do ZIP Python
quitacao_srvarm.py, migrar_contadores_e1.py, quitacao_lj.py, agente_quitacao.py,
completa_7dias.py, quitacao_recibos_lab.sql e instalar_quitacao_e1.ps1.
Entrada __main__.py: from quitacao_srvarm import main; main().
Conferir SHA256 antes de executar com Python314 -B no SRVARM como armuser03.
Com --instalar, verifica a identidade e os contadores, cria SD_QUIT_RECIBOS
se ausente, provisiona a chave de usuário e agenda o diagnóstico S4U a cada
10 minutos. Vincular apenas a parte pública conferida (PUBLICA_E1, expoente
65537, PEM SubjectPublicKeyInfo) à empresa 1, sem substituir vínculos.
Sem argumentos, apenas leitura no Firebird e envio de estado. Confirmar o
primeiro contato automático antes de considerar concluída a implantação.
Para pausar o diagnóstico, desabilitar apenas SuperDunga - Quitacao E1 Previa.
O cron de elegibilidade é independente. Nenhum usuário LJ de escrita configurado.

## Versão 1.1.0: implantação sem ativação

1. Manter a agenda em prévia. Após a estrutura 1.0 aplicar scripts/quitacao_modo_e1.sql
   (MariaDB, idempotente). Não muda o cron nem o vínculo RSA. Verificar modo PREVIA.
2. Publicar juntos os arquivos PHP de quitação, incluindo o receptor de espelhos.
   O agente 1.0.0 continua restrito a status. Instalar o pacote 1.1.0 da mesma
   forma descrita acima, com a tarefa ociosa. O instalador só substitui o pacote
   anterior de hash conhecido. Não executar manualmente uma rodada financeira.
3. Sem usuario_lj.txt o agente permanece em diagnóstico. Somente após aprovação,
   provisionar em %LOCALAPPDATA%\SuperDunga-Quitacao-E1\usuario_lj.txt o código
   numérico LJ do responsável, não uma senha. Não assumir o usuário dos ensaios.
   Verificar ZCONFIG005 da empresa 1 e conferir versão, código e contato no painel.
4. A ativação financeira é outra operação. O Master autoriza INDIVIDUAL com um CR
   elegível. A agenda e o receptor restringem as retiradas ao título e à sua taxa.
   Só liberar REAL após confirmação pela incremental, conferência operacional e
   nova autorização explícita. REAL abrange também os antigos, nunca os futuros.
5. Pausar impede novas retiradas, mas não desfaz transações em curso. Voltar
   à prévia preserva as reservas e suspende o processamento financeiro. Não
   reenfileirar ENVIANDO manualmente. Conferir o espelho e os eventos antes de
   retomar. Cada mudança invalida a versão da agenda usada pelo agente anterior.
   Não há transferência bancária ou conciliação de extrato nesta etapa.

Ensaio: SD_QUIT_PILOTO=1 em tests/test_quitacao_lj.py usa apenas a cópia, CGI
local com chave efêmera e MariaDB descartável. Verifica os dois modos financeiros,
retorno à prévia, bloqueio de versão vencida, taxas, estorno e foto antiga.
Separadamente, SD_QUIT_PILOTO=0 com SD_QUIT_ESTORNO=rede exercita recuperação.

## Etapa 2: transferências E1 (desativada por padrão)

O agente principal usa o canal autenticado existente após a fila normal. Não há outro cron.
Requer scripts/transferencias_recebiveis_e1.sql, regras e contas vigentes, PHP com mbstring,
agente com suporte a transferências, agenda REAL e SD_TRANSFERENCIAS_E1_OPERADOR no
ambiente do receptor PHP (ID positivo do operador SuperDunga autorizado para auditoria,
distinto do usuário LJ). Não definir no ambiente produtivo durante a homologação.

Somente créditos livres da empresa 1. Exigir correspondência única nos dois sentidos,
valor exato, composição completa e baixas e taxas confirmadas. Para PIX por CNPJ comparar
minutos de captura com o histórico do BB, admitindo escrituração até sete dias depois.
Sem intermediária, conciliar somente um movimento individual sem taxa. As reservas usam
extrato_id e quitacao_id únicos. Até dez transferências por chamada; o débito 143 e o
crédito 179 são atômicos e identificados por SDX:<extrato_id> e ORIGEMCPART.
Somente outro ciclo com o par espelhado pode conciliar o 179. A mesma rotina de
conciliação manual registra auto_recebiveis. Composição alterada, par inválido ou
retorno incompleto por mais de uma hora exigem revisão, sem reenvio automático.
Não excluir reservas nem liberar estorno de baixa já reservada sem revisar as duas pontas.

Ensaio isolado: SD_QUIT_PILOTO=1 e SD_TESTE_TRANSFERENCIAS=1 em tests/test_quitacao_lj.py.
Usar MariaDB descartável em loopback:33791 e SD_ARM_COPIA offline. Sem a segunda
variável, o ensaio original continua incluindo os estornos.

## Limites

Antes de ativar em produção: validar a chave da conta executora, identidade fixa do banco e usuário técnico aprovado, concorrência com gravação real pelo LJ, escala e retorno de estornos reais. Não restaurar nem renumerar IDs da fila separadamente dos lançamentos LJ.
