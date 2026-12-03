# IVB por empresa

O SuperDunga identifica o lote pelo ID da empresa no painel. `EmpOrigem`
e `EmpDestino` identificam os registros no Firebird principal e auxiliar;
nao precisam ser iguais entre si nem ao ID no SuperDunga.

- Sem `IVB_EMPRESAS_HABILITADAS`, somente a empresa 1 aparece no modulo.
  A lista e uma liberacao de operacao; nao pode ser alterada pelo formulario.
  O Master configura a empresa selecionada. Master e Operador executam,
  desde que tenham acesso ao grupo Fechamento.
- A configuracao usa `fechamento_ivb_config.empresa_id`. As demais empresas
  nao herdam os enderecos, codigos ou data inicial do piloto.
- Dados privados de outras empresas ficam em
  `IVB_EMPRESAS_DIR/empresa-<id>/{previa,conectores,homologacao,producao}`.
  Crie os diretorios reais fora da raiz web. O historico operacional fica
  no estado privado do canal de producao (ultimas 100 etapas finalizadas ou
  inconclusivas por empresa). O diario SQLite de cada agente tambem valida
  a empresa e nao deve ser compartilhado.
- As variaveis `IVB_E<id>_<sufixo>` fornecem hashes, identidades dos bancos
  e chaves de habilitacao de cada conector. Use tokens exclusivos por
  empresa e lado. O fallback para as variaveis e diretorios legados vale
  apenas para o piloto. Nunca coloque credenciais no painel ou no Git.
- Os endpoints dos conectores recebem `empresa=<id>`; sem esse parametro
  continuam atendendo apenas os agentes legados do piloto.
  Para conferir a configuracao web de outra empresa, cadastre tambem
  os sufixos `BANCOORIGEM`, `BANCODESTINO`, `EMPORIGEM` e
  `EMPDESTINO` no ambiente privado da empresa.
  Grave os codigos no config da empresa no painel. Os enderecos nao sao
  editaveis no formulario; os vinculos internos anteriores permanecem.
- Na aba Conexoes, o Master ve o ultimo caminho confirmado pelo conector
  em uma transacao de leitura. Recibos antigos, sem caminho, nao servem
  como confirmacao. Atualize a rota web antes dos conectores e rode o teste
  de prontidao dos dois lados para preencher a tela.

## Antes de habilitar outra empresa

O pacote de Cadastros e Vendas manuais usa o guia
[IVB_INSTALACAO_EMPRESA.md](armazem/integracao_superdunga/IVB_INSTALACAO_EMPRESA.md).
Compile o ZIP com `empacotar_ivb_empresa.ps1`. Esse pacote nao habilita
Compras, CT-e nem a integracao automatica.

1. Preparar os conectores e conferir a identidade do principal e do
   auxiliar e os codigos Firebird em modo de leitura.
2. Gerar as views/roles restritas para o ID e o codigo de cada lado,
   validar o mapa do JAR e executar o fluxo em copias da empresa.
   O mapeamento e o transporte sao parametrizados; os scripts antigos de
   homologacao do Armazem continuam exclusivos do piloto.
3. Homologar compras, CT-e, vendas, estoque e recuperacao entre commits
   antes de habilitar a gravacao ou o disparo manual da empresa.
