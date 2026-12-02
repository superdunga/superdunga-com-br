# Firebird: permissoes para a conferencia do IVB da empresa 1

Este roteiro e para o administrador do Firebird. Vale apenas para as acoes
`identificar` e `conferir` do executor de prontidao no Armazem. Nao habilita
integracao, agente, cron nem gravacao de cadastros, compras ou vendas.

## Antes de aplicar

- Confirme que os dois servidores executam Firebird 4 e confira a identidade de
  cada banco antes de rodar seu bloco. Nao rode ambos os blocos no mesmo banco.
- Provisione duas contas dedicadas e distintas na respectiva configuracao de
  seguranca: `SD_IVB_ORIGEM_RO` e `SD_IVB_AUX_RO` (nomes sugeridos).
  Use senhas fortes e distintas, mantidas fora do repositorio, da linha de
  comando e do relatorio. Nenhuma conta deve ser dona do banco ou administradora.
- Confira permissoes efetivas ja concedidas a `PUBLIC`, aos usuarios, a
  roles herdadas e via mapeamentos. Os GRANTs abaixo nao removem privilegios
  preexistentes. Se houver acesso efetivo fora do escopo, pare e revise com
  o administrador; nao altere `PUBLIC` sem avaliar os outros sistemas.
- O executor conecta com `no_db_triggers=True`. A role precisa estar ativa na
  conexao, por isso o `GRANT DEFAULT`. `IGNORE_DB_TRIGGERS` permite que essa
  sessao suprima gatilhos de banco relacionados a conexao/transacao. Nao concede
  escrita em tabelas nem muda o comportamento das outras sessoes. Se esses
  gatilhos implementarem auditoria ou controle de acesso, o administrador deve
  aprovar a excecao; nao contorne a falha removendo a opcao do executor.

## Principal: contagem de candidatos

Use o [script do principal](prontidao_ivb_views_empresa_1.sql). Ele cria as
views `SD_IVB_E1_*` com `WHERE EMPRESA = 1` e somente as colunas usadas
pela conferencia. A conta recebe SELECT apenas nas views autorizadas, nunca
nas tabelas base. Crie as views como administrador autorizado a conceder
acesso aos objetos de origem.

No config de referencia enviado, os parametros de compras e CT-e acima estao
em `S`: nesse perfil, descomente ambos os GRANTs. Confira o perfil salvo antes
de aplicar. Os demais acessos sao condicionais e apenas no principal:

| Parametro marcado como S | Views com SELECT |
| --- | --- |
| `ImportFuncionarios` | `SD_IVB_E1_REP001` |
| `ImportCaixaBanco` | `SD_IVB_E1_BNC003`, `SD_IVB_E1_BNC004`, `SD_IVB_E1_BNC002` |
| `ImportTipoMovimetacao` | `SD_IVB_E1_BNC005`, `SD_IVB_E1_BNC008`, `SD_IVB_E1_BNC014` |

Se o roteiro antigo ja tiver sido aplicado, revogue os SELECTs diretos
concedidos a role e revise os acessos herdados antes de liberar as contas.
O executor nao volta a consultar tabelas base se a view faltar ou se o
acesso for negado.

## Auxiliar: somente identificacao

Use o [script do auxiliar](prontidao_ivb_auxiliar_empresa_1.sql) somente
no Firebird auxiliar do Armazem. Ele cria e atribui a role da conferencia.

Nao conceda SELECT em tabelas de negocio no auxiliar. Em ambos os bancos, a
identificacao usa `MON$DATABASE` e a verificacao de leitura usa somente a
propria transacao em `MON$TRANSACTIONS`. Nao conceda monitoramento de outras
conexoes, acesso geral de leitura, escrita, DDL ou `EXECUTE`. Essa conferencia
nao consulta estoque no auxiliar nem le `EST006`, `EST008`, `EST022`,
`CP001`, `CR001` ou `BNC001` em nenhum dos lados.

## Validacao antes de usar em producao

1. Teste com as contas dedicadas em copias isoladas e sem permissao de escrita.
   Confira se cada conexao abre com a role ativa (`RDB$ROLE_IN_USE`), se o
   executor identifica ambos os bancos e se `MON$READ_ONLY = 1` na transacao
   usada pelo executor.
2. Rode `conferir` nas copias com o perfil aprovado. Com a conta do principal,
   verifique que `SELECT COUNT(*) FROM SD_IVB_E1_EST007 WHERE EMPRESA <> 1`
   devolve zero mesmo com dados de outra empresa na copia, e que
   `SELECT COUNT(*) FROM EST007` e negado. Revise os privilegios efetivos;
   nao tente escrever para comprovar a restricao em producao.
3. Somente depois planeje a primeira conferencia em producao. A liberacao da
   integracao com escrita exige outra revisao e autorizacao.

Referencias oficiais: [views][views], [roles][role], [GRANT e roles padrao][grant],
[privilegios de sistema][priv], [tabelas de monitoramento][mon].

[role]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-security-role.html
[views]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-ddl-view.html
[grant]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-security-granting.html
[priv]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-security.html
[mon]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-appx05-montables.html
