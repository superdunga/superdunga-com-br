# Quitação de recebíveis: homologação do Armazém

Escopo: servidor principal, empresa 1, CM 14, CIELO_API_OUTROS. Não instalar em produção.
Sem transferências ou conciliação de extrato. Nenhum agente fiscal participa.

## Fluxo

- A agenda prepara uma reserva por CRCONTADOR e recebível. A preparação não altera o saldo.
- quitacaoRetirar revalida o vínculo e os valores e registra ENVIANDO antes de entregar o comando. Não repetir em caso de timeout.
- quitacao_lj.gravar exige uma conexão dedicada à cópia SD_QUIT_*.fdb. Confere MON$DATABASE, data, chave, versão, conta e tipo. Usa bloqueios por registro sem espera. O identificador do usuário LJ é argumento obrigatório. O teste usa 6, não é uma configuração operacional.
- Por título: uma transação com CR001, CR003 e BNC001. SDQ:<id> identifica o lançamento em OBSBAIXA e HISTMOV. A taxa não reduz o crédito bruto.
- A agenda executa quitacaoConferirIncremental sobre o espelho antes de preparar outros títulos. Exige correspondência única dos três registros, não a resposta do agente. Se faltar evidência, mantém ENVIANDO. Nenhuma alteração nas cargas preexistentes.
- As parcelas de taxa já confirmadas são reservadas por data e conta intermediária. Entradas tardias geram complemento. O gravador relê cada baixa antes da despesa tipo 147. A referência SDT:<id> identifica o movimento no espelho. Sem intermediária, não é gerada taxa nesta etapa.

## Teste local

Usar instância MariaDB descartável em 127.0.0.1:33791, sem acesso externo, e dependências do laboratório de integração. Definir SD_ARM_COPIA (arquivo offline), SD_FBCLIENT (biblioteca embarcada), SD_PHP (CLI com pdo_mysql). Executar python -B tests/test_quitacao_lj.py sem otimização. O teste duplica a cópia, usa as rotas Flask com conexão substituída, envia JSON ao receptor PHP local e remove seu banco de teste. Não usa os agendamentos ou os endereços da produção.

Ensaio de 29/12/2026: títulos 89441, 89463 e 89467 da cópia ARM.FDB. Vínculos de teste reproduzidos a partir da chave do LJ; origem, contas e taxas simuladas. Vencimento 24/12/2026. Duas entradas na conta 12 (14,03 e 32,86), uma na 29 (5,27). Despesa única 0,40 na 12. Testadas reversão por falha, duplicidade, versão antiga, data futura, taxa divergente e entrega incompleta dos espelhos.

## Piloto de prévia 24 horas

Empresa 1, CM 14, CIELO_API_OUTROS. O cron privado de exemplo usa */10 em
todas as horas e todos os dias. A agenda inicia pausada. Para instalar,
aplicar scripts/quitacao_recebiveis.sql no MariaDB, publicar o módulo e o
script privado, configurar o cron e ativar a prévia no painel Master.
Fora da base de homologação, cada ciclo registra apenas o resumo no histórico,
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

## Estorno individual solicitado no painel (somente laboratório)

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
Proteção restrita ao receptor de laboratório. Não simula reaproveitamento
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

## Limites

Antes de ativar em produção: validar a chave da conta executora, identidade fixa do banco e usuário técnico aprovado, concorrência com gravação real pelo LJ, escala e retorno de estornos reais. Não restaurar nem renumerar IDs da fila separadamente dos lançamentos LJ.
