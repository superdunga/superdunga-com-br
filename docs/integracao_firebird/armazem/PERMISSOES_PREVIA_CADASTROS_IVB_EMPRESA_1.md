# Permissoes para a primeira previa de cadastros do IVB

Escopo: empresa 1, Armazem, Firebird 4. Estes scripts sao para preparacao
e revisao. Nao foram aplicados em producao. Eles alteram metadados e
permissoes se o administrador os executar; nao modificam registros da
empresa, crons, o IVB original ou a configuracao publicada.

| Banco | Conta existente | Role nova | O que as views retornam |
| --- | --- | --- | --- |
| Principal | `SD_IVB_ORIGEM_RO` | `SD_IVB_CAD_PRINC_RO` | Chaves da empresa 1 com `REGIMPORT = 'N'` |
| Auxiliar | `SD_IVB_AUX_RO` | `SD_IVB_CAD_AUX_RO` | Chaves existentes da empresa 1, independentemente de `REGIMPORT` |

Use o [SQL do principal](previa_ivb_cadastros_principal_empresa_1.sql) e o
[SQL do auxiliar](previa_ivb_cadastros_auxiliar_empresa_1.sql) apenas no
banco indicado. As roles de identificacao dos conectores permanecem
intactas. As novas roles recebem apenas `SELECT` nas views
`SD_IVB_CAD_E1_*`, sem poder conceder permissoes a terceiros.

## O que pode ser comparado

- As 14 tabelas do perfil de referencia cobrem grupos, subgrupos, marcas,
  produtos, consumo, tributacao, CFOP, clientes, planos de pagamento, cidades,
  fornecedores, vendedores e tipos de recebimento e pagamento.
- Confirme o perfil salvo antes de aplicar. Para cada tabela desativada, omita
  sua view e seu GRANT nos dois scripts. Os grupos opcionais de funcionarios,
  caixa/banco e tipos de movimentacao ficam fora da primeira previa.
- Chave pendente no principal e ausente no auxiliar: candidata a inclusao.
  Chave pendente presente nos dois: candidata a atualizacao pelo IVB, sem
  determinar se os demais campos mudaram. Uma chave so do auxiliar nao
  gera acao e deve permanecer intacta.
- As views nao expoem nomes, descricoes, documentos, valores, estoque ou
  registros de outras empresas. Nao ha acesso a compras, vendas ou financeiro.

## Antes de aplicar

1. Confirme as identidades e a versao dos dois bancos. Use um administrador
   autorizado a criar views e conceder acesso aos objetos de origem.
2. Troque as senhas padrao das contas de leitura antes de ampliar seu acesso
   e use credenciais distintas. Nao use a conta administrativa no conector.
3. Revise o acesso efetivo ja concedido por `PUBLIC`, pelas proprias contas,
   por mapeamentos e por roles herdadas. Os scripts nao revogam acessos
   preexistentes. Se houver acesso direto as tabelas ou escrita, nao libere
   a previa ate o administrador resolver a divergencia.
4. Teste o login com cada conta e sua role padrao. Confira que o `SELECT`
   nas views funciona, que nao retorna chaves de outra empresa e que o
   `SELECT` direto na tabela base e negado. Nao use tentativas de escrita
   para validar permissoes em producao.

O coletor antigo de previas nao deve ser apontado para essas contas: ele
consulta tabelas base e usa descricoes. A nova previa publicada deve ler
somente as views, com um conector por servidor, sem recorrer ao coletor
antigo se uma view faltar. Essa integracao nao esta habilitada por estes
scripts.

## Piloto publicado da nova previa

- O canal de cadastros fica desligado por padrao. Habilite
  `IVB_CADASTROS_HTTPS=S` no PHP somente apos homologar a publicacao e as
  permissoes, mantendo os demais fluxos inalterados.
- Configure `IVB_CADASTROS_IDENTIDADE_PRINCIPAL` e
  `IVB_CADASTROS_IDENTIDADE_AUXILIAR` com as assinaturas aprovadas dos
  bancos, verificadas de forma independente. O site exige a configuracao
  privada e um token HTTPS distinto de cada lado. Use tokens proprios para
  esta etapa e nao reutilize credencial que tenha aparecido em console.
- O Master da empresa 1 abre uma previa em **Cadastros**. O perfil salvo
  define as tabelas do lote. Em cada servidor, rode o conector atualizado
  com `--previa-cadastros` ou com o parametro `-PreviaCadastros` do
  lancador. O caminho e o usuario do Firebird continuam locais e fixos.
- As entregas podem ocorrer em qualquer ordem, uma por conector. O
  SuperDunga mostra os totais e ate dez chaves de amostra por tabela depois
  de receber as duas. O lote fica disponivel por 30 minutos. O diretorio
  privado mantem apenas o ultimo lote em disco ate ser substituido ou
  removido pelo administrador. Nao ha cron nem gravacao no Firebird.

Referencias: [views do Firebird 4][views] e [concessao de permissoes][grant].

[views]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-ddl-view.html
[grant]: https://firebirdsql.org/file/documentation/chunk/en/refdocs/fblangref40/fblangref40-security-granting.html
