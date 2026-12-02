# Piloto IVB publicado: dois conectores independentes

Este piloto apenas verifica o caminho de comunicacao. Cada conector abre
somente o Firebird da propria maquina via `localhost:3050`, confirma o
arquivo esperado e a transacao somente leitura e envia a assinatura do banco
ao SuperDunga via HTTPS de saida. Nenhum conector chama o outro nem recebe
comandos. Nao depende de Tailscale, IP da rede local entre os servidores ou
porta Firebird publica. Nao altera o IVB original, o agente de previas nem crons.

## Site publicado

1. Publique apenas `ivb_conector_agente.php` e `ivb_conector_prontidao.php`
   em `modulos/fechamentodecaixa`. A rota responde 404 por padrao.
2. Gere dois tokens aleatorios distintos, cada um com 32 bytes codificados
   em hexadecimal minusculo. Configure somente os hashes SHA-256 (64 caracteres
   hexadecimais) nas variaveis privadas `IVB_CONECTOR_PRINCIPAL_SHA256` e
   `IVB_CONECTOR_AUXILIAR_SHA256`. Cada conector recebe apenas seu proprio token.
3. Configure `IVB_CONECTOR_ESTADO_DIR` com diretorio privado preexistente, fora
   da arvore web, acessivel somente ao usuario do PHP e administradores
   autorizados. Entao defina `IVB_CONECTOR_PRONTIDAO=S` apenas para o piloto.
   A confirmacao grava no site somente `prontidao-principal.json` ou
   `prontidao-auxiliar.json`. O acesso e autenticado e exclusivo por lado.

No cPanel, se a variavel `IVB_CONECTOR_PRONTIDAO` nao estiver definida, a rota
aceita `piloto.json` em `.superdunga/secrets/ivb_conectores_empresa1` no home
privado. Use JSON com `ativo: true`, `valido_ate` (epoch UTC inteiro, no
maximo 24 horas no futuro), `principal_sha256` e `auxiliar_sha256`. O
diretorio privado tambem recebe os registros de prontidao. Desative com
`ativo: false` ou aguarde a expiracao. Nunca armazene os tokens nesse JSON.

## Cada servidor Armazem

1. Configure a conta dedicada conforme o [roteiro de permissoes](PERMISSOES_PRONTIDAO_IVB_EMPRESA_1.md).
   Para esta acao unica de identificacao, basta a role apropriada com
   `IGNORE_DB_TRIGGERS`; as views no principal so sao necessarias para a
   conferencia que lista contagens. Use o Python com `fdb` e o cliente
   Firebird ja preparado no respectivo servidor.
2. Use o diretorio local `integracao_superdunga` completo. No PowerShell,
   execute `& .\executar_conector_prontidao_ivb.ps1 -Lado principal -Python $python`
   no SRVARM e o mesmo comando com `-Lado auxiliar` no auxiliar. Em cada
   maquina, `$python` deve apontar para o executavel local de Python com
   `fdb` instalado.
3. Informe a senha da conta dedicada e o token daquele lado nos prompts
   mascarados. O lancador nao grava nem passa segredos como argumentos e
   restaura o ambiente do processo no final. HTTPS exige certificado
   confiavel e nao segue redirecionamentos.
4. Confirme que os dois retornaram sucesso, que os arquivos privados foram
   atualizados neste teste e que as assinaturas correspondem aos bancos
   esperados, conferidos de forma independente. Nao habilite rotinas de
   importacao ou de gravacao com base apenas nesse teste.

Para encerrar o piloto, desative `IVB_CONECTOR_PRONTIDAO` no site e nos
conectores. Nao ha tarefa recorrente instalada por este piloto.
