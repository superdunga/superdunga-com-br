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

## Observacoes

- A rapida do `enviar_dados.py` pula `EST004`, `EST005` e `EST006`.
- Por isso, `atualizar_produtos_firebird.py` foi adicionada ao final da rapida para atualizar produtos, compras e itens alterados sem esperar a completa.
- Os saldos oficiais usam `SP_CALCESTOQUE_LOJA` e `SP_CALCESTOQUE_RESERVA`; o disponivel e geral menos reservado.
- `REP001` e `FUNC001` entram na rotina rapida porque sao tabelas pequenas e com `REGSTAMP`.
- `REP001` grava no SuperDunga como `armazem_REP001`.
- `FUNC001` grava no SuperDunga como `armazem_FUNC001`.
- Os logs grandes da pasta `logs` nao foram copiados para o projeto.
