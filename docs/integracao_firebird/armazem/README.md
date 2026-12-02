# Integracao Firebird - Armazem

Arquivos copiados de:

```text
C:\Users\user\Downloads\integracao_armazem
```

Estrutura original copiada:

```text
integracao_superdunga
htdocs
```

Destino no servidor Armazem:

```text
C:\integracao_superdunga
```

API local:

```text
htdocs\firebird_teste.py
```

## Rotina rapida

Arquivo chamado:

```text
C:\integracao_superdunga\iniciar_firebird_api.bat
```

Etapas:

1. `enviar_dados.py` em modo padrao rapido.
2. `atualizar_embalagens_firebird.py --empresa 1 --firebird-empresa 1`.
3. `atualizar_produtos_firebird.py --empresa 1 --firebird-empresa 1`.
4. `sincronizar_estoque_calculado.py --empresa 1 --firebird-empresa 1`.

## Rotina completa

Arquivo chamado:

```text
C:\integracao_superdunga\enviar_dados_completo.bat
```

Comando principal:

```bat
"C:\Users\armuser03\AppData\Local\Programs\Python\Python314\python.exe" -u "C:\integracao_superdunga\enviar_dados.py" completo
```

Ao final, a rotina completa tambem executa `sincronizar_estoque_calculado.py`
para atualizar estoque geral, reservado e disponivel pelas procedures oficiais.

## Testes uteis

Executar rotina rapida:

```powershell
Set-Location "C:\integracao_superdunga"
.\iniciar_firebird_api.bat
Get-Content C:\integracao_superdunga\logs\atualizar_produtos.log -Tail 100
Get-Content C:\integracao_superdunga\logs\atualizar_embalagens.log -Tail 50
```

Executar produtos/compras isolado:

```powershell
Set-Location "C:\integracao_superdunga"
& "C:\Users\armuser03\AppData\Local\Programs\Python\Python314\python.exe" -u "C:\integracao_superdunga\atualizar_produtos_firebird.py" --empresa 1 --firebird-empresa 1
```

Executar estoque calculado isoladamente:

```powershell
& "C:\Users\armuser03\AppData\Local\Programs\Python\Python314\python.exe" -u "C:\integracao_superdunga\sincronizar_estoque_calculado.py" --empresa 1 --firebird-empresa 1
```

Executar rotina completa:

```powershell
Set-Location "C:\integracao_superdunga"
.\enviar_dados_completo.bat
Get-Content C:\integracao_superdunga\logs\sincronizacao_completa.log -Tail 200
```

## Estoque do auxiliar para a previa IVB

No servidor principal Armazem, apos instalar o script isolado em
`C:\integracao_superdunga`, consulte pelo codigo do produto:

```powershell
& "C:\Users\armuser03\AppData\Local\Programs\Python\Python314\python.exe" "C:\integracao_superdunga\consultar_estoque_ivb_auxiliar.py" --usuario SYSDBA 000001
```

O script consulta apenas o Firebird auxiliar (empresa 1) em transacao de
leitura. Usa `SP_CALCESTOQUE_LOJA` com as datas `01.01.3000` e `01.01.1000`,
sem descontar reservas, como o IVB atual. O JSON devolve o saldo decimal como
texto, sem arredondar. Codigo ausente, saldo nulo e erro de conexao nao viram
saldo zero. Nao envia vendas nem altera o estoque sincronizado.

## Previa de cadastros IVB

A tela Fechamento > Integracao de Vendas (Master, empresa 1) solicita a previa
ao agente do servidor principal Armazem. Nao usa arquivo manual.

- No PHP da instancia acessada pelo operador, configure `IVB_PREVIA_DIR` para
  um diretorio privado preexistente, gravavel pelo PHP e fora da raiz publica
  e de qualquer alias HTTP. Configure `IVB_PREVIA_TOKEN_SHA256` com o SHA-256
  hexadecimal de um token aleatorio exclusivo deste agente.
  No hosting, como alternativa, use a pasta privada
  `.superdunga/secrets/ivb_previa_empresa1` no home da hospedagem, fora de
  `public_html`,
  e coloque apenas o hash SHA-256 em `token.sha256`.
- No Armazem, coloque `agente_previa_ivb.py` ao lado de
  `gerar_previa_cadastros_ivb.py` e `consultar_estoque_ivb_auxiliar.py`.
  Configure `PYTHONPATH=C:\xampp\htdocs`, `IVB_PREVIA_AGENTE_URL` (URL HTTPS
  de `modulos/fechamentodecaixa/ivb_previa_agente.php` na mesma instancia),
  `IVB_PREVIA_TOKEN`, `IVB_FIREBIRD_AUXILIAR_USUARIO` e
  `IVB_FIREBIRD_AUXILIAR_SENHA` no ambiente privado do processo. Nao coloque
  credenciais nos scripts, na URL ou nos logs.
- Execute `agente_previa_ivb.py` com o Python do agente local. Enquanto ativo,
  ele busca um pedido a cada 4 segundos, sem consultas ao Firebird se nao
  houver pedido. Nao requer porta de entrada no Armazem nem alteracao de cron.

Para inicializar com o Windows do Armazem, use
`instalar_servico_previa_ivb.ps1` em um PowerShell elevado da mesma conta
`armuser03`, com `ServicoPreviaIVB.cs` e `agente_previa_ivb.py` ao lado. O
instalador nao substitui servicos existentes, usa a mesma conta Windows do
Python e protege token e senha Firebird com DPAPI. O servico
`SuperDungaIVBPrevia` inicia automaticamente e o log fica em
`%ProgramData%\SuperDunga-IVB-Previa\agente.log`. Nao rode o agente manual
em paralelo. Se o Windows recusar o logon do servico (erro 1069), confira
a credencial Windows e o direito de logon como servico dessa conta.

A fila aceita um pedido ativo por vez. Somente o Master que solicitou ve o
resultado. O pedido expira apos cinco minutos; o resultado expira cinco
minutos apos ficar pronto. A proxima chamada da fila remove a previa expirada,
e o agente ativo faz essa verificacao automaticamente.

A previa considera as 14 tabelas de cadastro habilitadas no IVB do Armazem e
seleciona `REGIMPORT = 'N'` no principal. Identifica inclusao ou atualizacao
pela chave de gravacao do IVB no auxiliar, sem comparar todos os campos
nem importar notas de entrada ou vendas. Nao altera os bancos.

O pedido usa os parametros salvos na aba Configuracao. As opcoes dos 14
cadastros ja mapeados selecionam quais tabelas consultar. Para usar uma
selecao diferente da original, atualize no Armazem `agente_previa_ivb.py` e
`gerar_previa_cadastros_ivb.py` juntos: o agente antigo nao recebe pedidos
filtrados. Os bancos e codigos de empresa homologados permanecem fixos;
a interface nao redireciona as conexoes do servico. A previa ainda nao
aplica as opcoes de caixa e banco, tipos de movimentacao, funcionarios
ou dias de cadastros modificados e avisa se forem alteradas.

### Paridade dos cadastros opcionais

O bytecode do IVB original chama estes importadores quando as respectivas
opcoes estao habilitadas:

- Funcionarios: REP001.
- Caixa e banco: BNC003, BNC004 e BNC002, nessa ordem.
- Tipos de movimentacao: BNC005, BNC008 e BNC014, nessa ordem.

BNC014 consulta todos os registros da empresa e nao marca REGIMPORT na origem.
As outras seis consultam REGIMPORT = 'N' e tem marcacao na origem.
Use `mapear_campos_ivb.py JAR --incluir-opcionais` para extrair o contrato
do JAR sem executa-lo e `auditar_cadastros_ivb.py coletar ... --incluir-opcionais`
em cada Firebird para comparar os metadados em modo somente leitura.
O executor de homologacao aceita o mapa opcional e testa a carga em duas
copias isoladas. A previa e a gravacao em producao permanecem inalteradas.
Na simulacao manual e automatica, `ImportCaixaBanco`, `ImportTipoMovimetacao`
e `ImportFuncionarios` selecionam os grupos opcionais. A data
`DataInicialVendas` se aplica somente a vendas, inclusive no dia inicial.
Os parametros de vendas sao guardados com a previa e conferidos na confirmacao.

Auditoria somente leitura de 01/12/2026, lote `20261201-065758`: as sete
tabelas opcionais tem as mesmas colunas e chaves nos dois Firebirds do
Armazem. O auxiliar coincide com o modelo de homologacao nos metadados
coletados. Sete gatilhos em REP001, BNC003, BNC004 e BNC002 divergiram no
hash bruto, mas tem o mesmo tipo, ordem, estado e texto apos desconsiderar
recuos, espacos no fim da linha e linhas em branco. Os relatorios da
auditoria ficaram em Downloads no servidor principal.

Para executar o fluxo isolado com a configuracao salva da empresa 1, use
`executar_ivb_homologacao.py` com `--php`, `--dll`, `--jar`,
`--auxiliar`, `--modo`, `--instante` e `--fim`. O auxiliar precisa
ser uma copia temporaria criada por `criar_auxiliar_teste`. O leitor PHP
funciona apenas pela linha de comando, faz somente leitura da configuracao
e fornece uma lista restrita de parametros, sem conexoes ou credenciais.
Alteracoes em parametros ainda nao aplicados bloqueiam a homologacao.
O executor confirma apenas vendas aptas nas copias e emite o resultado em
JSON. Nao instala um agendador nem modifica o agente em producao.

Em `--modo continuo`, omita `--instante` e `--fim`: o executor usa a hora
de Sao Paulo e recarrega a configuracao salva. A cadencia automatica
respeita `IntegraAuto` e `TempoVerifica` e compartilha o bloqueio com o
modo manual. Cada execucao deixa um `relatorio-ivb-*.json` ao lado das
copias. Uma confirmacao inconclusiva interrompe o modo continuo para
conferencia, sem reexecutar o lote. Este modo nao instala servico Windows
nem reinicia o agente atualmente instalado.

O inicializador `ServicoHomologacaoIVB.cs` usa o nome separado
`SuperDungaIVBHomologacao`. O pacote de teste usa duas copias ficticias,
um leitor PHP de fixture sem credenciais e runtimes locais. Extraia o
pacote em uma pasta nova sob ProgramData e execute
`testar_servico_ivb_homologacao.ps1` no PowerShell de administrador.
O teste registra o servico em modo manual, executa como LocalService,
verifica a saida, para e remove somente esse servico temporario. O log
e os relatorios permanecem no pacote; o servico de previa nao e alterado.

Em 01/12/2026, o teste do servico Windows foi executado no Armazem com o
pacote de homologacao. Resultado nas copias: 2 cadastros, 2 compras, 1 CT-e
e 1 venda ficticia. O servico temporario foi removido; `SuperDungaIVBPrevia`
permaneceu em execucao com o mesmo PID antes e depois. Nenhum Firebird de
producao foi alterado.

### Parametros de compras e CT-e

A homologacao le `ImportNTRevenda` (RV), `ImportNTConsumo` (SV/CS) e
`ImportConhTransporte` (EST043) separadamente. `FinancNotaCompra` controla
CP001 e BNC001 para as tres familias. `VerificarFornecedor=N` conserva o
codigo de fornecedor da origem na compra; com S, usa a correspondencia
por CGC no auxiliar. O corte inicial de vendas nao se aplica a entradas.

Em homologacao, uma compra ja existente no auxiliar pelo tipo (RV ou
familia SV/CS), codigo original do fornecedor e NUMDOC nao e importada de
novo. Quando a correspondencia e unica e a chave NF-e e igual ou ausente
nos dois lados, o executor reconfirma a nota no auxiliar e marca apenas
a origem. Nao altera itens, estoque ou financeiro dessa compra.
Correspondencias ambiguas, chave presente em outro documento ou chaves
divergentes (incluindo quando so um lado tem chave) bloqueiam o lote sem
marcar a origem. Documentos repetidos no mesmo lote tambem ficam pendentes.

A inicializacao observada no JAR usa `ImportConhTransporte` para preencher
`ImportTPPagamento`; essa dependencia ainda nao foi copiada.

### Cliente e substituicao nas vendas

Nos lotes manual e automatico do IVB original, `CLIENTE` vem da venda.
`ClientePadrao` so muda o codigo no importador por codigo e nao e enviado
ao executor de lotes. Com `DadosClienteNFCE=S`, o nome e CPF (pessoa fisica)
ou CNPJ (empresa) vem de CR002 no Firebird principal; sem cadastro, ou
com a opcao desligada, a homologacao grava os dois campos vazios, sem
reutilizar dados de outro cliente.

Com `ManterNome=S`, a descricao da substituicao e relida de EST004 no
auxiliar e incluida na assinatura da previa. A sugestao segue a ordem
observada no JAR: grupo e faixa, qualquer grupo na faixa, depois qualquer
produto com saldo. A faixa usa limites exclusivos de -20% e +10% do
PVENDA1 original e prioriza o maior saldo dentro de cada etapa.
`LevarCustoProduto` aparece no leitor do JAR, mas nao nos metodos de
gravacao revisados: os campos de custo do item vem da venda original.

Com `VerificarEstoque=N`, o fluxo de homologacao mantem o produto original,
nao sugere substituto e nao bloqueia saldo insuficiente. O teste confirmou
que o gatilho do auxiliar pode deixar saldo negativo nesse modo.
Com `SimplesNacional=S`, somente o item substituido usa CFOPDENTRO,
CSOSNCF e TRIBUTACAO do substituto em EST004. Sem troca, ou com Simples
desligado, o executor copia CFOPVENDA, CSTITEM e TRIBUTACAO de EST008
na origem. Mudancas no cadastro fiscal do substituto entre previa e
confirmacao exigem uma nova previa para a venda afetada.

### Confirmacao de vendas na homologacao local

O botao de gravacao permanece desativado fora do servidor PHP de
desenvolvimento em `127.0.0.1`. Para um teste local com login master na
empresa 1, o processo PHP precisa receber `IVB_HOMOLOGACAO_WEB_PYTHON`
(executavel com o modulo `fdb`) e `IVB_HOMOLOGACAO_WEB_CONFIG` (perfil
JSON local fora da raiz publicada). O perfil tem `empresa: 1`,
`gravacao_producao: false` e os caminhos `copias`, `dll` e `jar`.
Tambem aceita `parametros` e, opcionalmente, uma lista de numeros
`vendas` para limitar a selecao.
Use apenas o par `principal_teste.fdb` e `auxiliar_teste.fdb` em uma
pasta descartavel `sd-ivb-vendas-*` no diretorio temporario.

O executor de homologacao publica `divergencias-web.json` na mesma
pasta ao final dos modos manual e automatico. O card consulta esse
resultado ao abrir ou atualizar a pagina, sem upload do usuario.
Um novo resultado invalida a confirmacao anterior; uma confirmacao
local concluida atualiza a lista e remove as vendas integradas.

A previa consulta o estoque da copia, sem gravar vendas. A confirmacao
revalida as aptas e registra o resultado na pasta do lote. Em caso de
falha, consulte o diagnostico antes de confirmar novamente.

Nos caminhos de importacao de vendas do JAR original, os importadores
de CR001 e BNC001 nao sao chamados: o comando grava EST007 e EST008 com
`FINANCGERADO=N`. O importador de BNC001 e chamado pelos importadores
de compras e CT-e em outro fluxo. A geracao posterior do financeiro
ou da NFC-e no auxiliar nao faz parte deste comando.

### Fila HTTPS em homologacao

As rotas ficam fechadas por padrao. O teste requer HTTPS verificado,
`IVB_EXECUCAO_HOMOLOGACAO=S`, `IVB_EXECUCAO_FILA_DIR` (diretorio privado
dedicado, fora da raiz web) e `IVB_EXECUCAO_TOKEN_SHA256` (hash de um token
exclusivo da fila). O agente usa `IVB_EXECUCAO_TOKEN` e executa um pedido
por invocacao de `agente_execucao_ivb_teste.py PERFIL [--ca CA]`. O perfil
aponta para as copias temporarias, com `empresa: 1`,
`gravacao_producao: false`, `url` HTTPS do agente, `copias`, `dll`,
`jar` e `parametros`. A chamada nao instala outro agente.

O Master autorizado usa `integracao_vendas.php?execucao_ivb=1`, com CSRF.
O comando `preparar` roda cadastros e entradas nas copias e deixa as
vendas aptas aguardando outro pedido, `confirmar`, vinculado a preparacao
do mesmo operador. Cada pedido tem ID proprio para reenvio idempotente;
o agente nao recebe SQL ou caminhos pela fila. Perda da resposta ao
publicar o resultado reenvia somente a mensagem persistida. Um pedido
inconclusivo (ou retirado e interrompido) bloqueia novas gravacoes ate
conferencia; nao expira e nao e redistribuido automaticamente. O limite
de 128 pedidos protege este armazenamento de homologacao; nao limpe a
fila sem reconciliar o diario das copias.

Na aba Vendas, as pendencias com divergencia de estoque permitem
aceitar a sugestao do IVB ou buscar pelo codigo e pela descricao no
catalogo do auxiliar. O comando `validar` recebe somente as trocas do
lote atual; rele os saldos considerando a ordem e o consumo do lote, e
nao grava no Firebird. A confirmacao anterior deixa de valer. Na
confirmacao nova, somente as vendas aptas podem ser gravadas e o saldo
e conferido novamente. Escolhas e relatorios desta fila continuam
restritos a homologacao.

O teste de ponta a ponta usa TLS local, certificado verificado, as rotas
PHP e Firebird descartavel. Execute `test_agente_execucao_ivb_teste` com
as variaveis usuais dos testes Firebird, mais `IVB_TEST_PHP` e
`IVB_TEST_OPENSSL`. Nenhuma rota do agente de previas foi alterada.

### Prontidao do primeiro piloto

`executor_ivb_armazem.py` e um comando independente, sem operacoes
de gravacao no Firebird. Esta fechado por padrao e exige o Windows
`SRVARM`, `IVB_ARMAZEM_PRONTIDAO=S` e credenciais dedicadas de leitura
(`IVB_PRONTIDAO_PRINCIPAL_USUARIO`, `IVB_PRONTIDAO_PRINCIPAL_SENHA`,
`IVB_PRONTIDAO_AUXILIAR_USUARIO` e `IVB_PRONTIDAO_AUXILIAR_SENHA`).
Nao usa SYSDBA, nao recebe DSN por parametro e nao reutiliza a fila
nem as credenciais do agente de previas. O comando nao cadastra
usuarios nem pede mudanca de privilegios. Se a conexao com as
travas de leitura nao for aceita, a conferencia para.

Antes de usar `conferir`, siga o [roteiro de permissoes](PERMISSOES_PRONTIDAO_IVB_EMPRESA_1.md).
O inventario do principal exige views restritas a empresa 1; o auxiliar
continua sem acesso as tabelas de negocio.

O lancador `executar_prontidao_ivb.ps1` pode receber as credenciais
localmente em um prompt com senha mascarada. Ele nao salva as senhas
nem as passa como argumentos; o ambiente do processo e restaurado ao
sair. Em 01/12/2026, o pacote e um perfil de referencia sem segredos
foram preparados em uma pasta temporaria do SRVARM. A trava desligada
foi confirmada. Nao havia credenciais dedicadas configuradas e
nenhuma conexao ao Firebird de producao foi aberta.

Use o mesmo bloco `parametros` do leitor CLI de homologacao,
com `IntegraAuto=N`. O perfil privado deve ter
`formato: superdunga-ivb-armazem-prontidao-v1`, `empresa: 1` e
`gravacao_producao: false`. A primeira acao, `identificar PERFIL`,
confere os caminhos fixos e a transacao de leitura no Firebird e
imprime as assinaturas dos dois bancos. Apos conferencia independente
dos bancos, registre as duas assinaturas em `identidades` no perfil
(`principal`, `auxiliar`).

`conferir PERFIL --fim AAAA-MM-DD --jar ARQUIVO` rejeita identidade
divergente. Informa os candidatos de cadastro, compras, CT-e e vendas
na origem e os hashes do JAR e dos parametros. A data final limita
somente vendas. A contagem nao prova que todos os candidatos estao
aptos: a previa das entradas, a conferencia de estoque e a aprovacao
do lote manual ainda sao necessarias. Nao altera o IVB antigo, nao
instala servico, nao muda cron e nao habilita um piloto.

## Observacoes

- A rapida do `enviar_dados.py` pula `EST004`, `EST005` e `EST006`.
- Por isso, `atualizar_produtos_firebird.py` foi adicionada ao final da rapida para atualizar produtos, compras e itens alterados sem esperar a completa.
- Os saldos oficiais usam `SP_CALCESTOQUE_LOJA` e `SP_CALCESTOQUE_RESERVA`; o disponivel e geral menos reservado.
- `REP001` e `FUNC001` entram na rotina rapida porque sao tabelas pequenas e com `REGSTAMP`.
- `REP001` grava no SuperDunga como `armazem_REP001`.
- `FUNC001` grava no SuperDunga como `armazem_FUNC001`.
- Os logs grandes da pasta `logs` nao foram copiados para o projeto.
