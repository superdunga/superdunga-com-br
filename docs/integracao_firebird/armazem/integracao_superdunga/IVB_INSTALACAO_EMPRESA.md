# IVB manual por empresa

Pacote para Windows x64 e Firebird compatível com as views e os gatilhos do IVB (validar no Firebird de destino). Instala o agente de Vendas e dois agentes de Cadastros. Não instala crons, não inicia serviços e não altera o piloto do Armazém. Compras e CT-e não são habilitados por este instalador.

## Preparação

Antes de qualquer alteração no banco oficial, trabalhe com uma cópia restaurada de cada banco. Valide o layout com o JAR do IVB usado pela empresa, as opções de catálogo, a reserva de números e a baixa de estoque. Para produção, gere o conjunto novamente com as identidades dos bancos oficiais. O pacote não leva JAR, credenciais ou dados de qualquer empresa.

Monte `perfil-empresa.json` com:

- `empresa`: ID no SuperDunga, por exemplo 5.
- `computador`: nome Windows da máquina que hospedará Vendas. Ela deve alcançar os dois Firebirds pela rede interna.
- `fbclient`: caminho absoluto da DLL x64 compatível.
- `bancos.principal` e `bancos.auxiliar`: cada um com `host`, `caminho` (caminho absoluto .FDB no respectivo servidor), `codigo_empresa` (código Firebird, não o ID do painel) e `identidade`. Para obter a identidade por consulta somente leitura, execute `identificar_banco_ivb.py` com o Python do pacote e os argumentos `lado host caminho fbclient usuario`. Repita para o outro lado.

Monte `config-empresa.json` com os parâmetros aprovados no painel, inclusive `EmpOrigem`, `EmpDestino`, `IntegraAuto=N`, `IntegraCadastros=S` e as opções `Import...` aplicáveis.

```powershell
.\arquivos\runtime\python.exe -B .\arquivos\preparar_instalacao_ivb.py IVB_NFCE.jar perfil-empresa.json config-empresa.json preparado
```

Revise os dois arquivos SQL. Crie usuários dedicados com senhas exclusivas e sem privilégios administrativos: `SD_IVB_E<ID>_P_{VRO,VRW,CRO,CRW}` no principal e `SD_IVB_E<ID>_A_{VRO,VRW,CRW}` no auxiliar. Aplique o SQL de cada lado **só no arquivo Firebird conferido**, após validar primeiro nas cópias. O gerador não se conecta ao banco; os scripts criam views/roles restritas e vinculam as contas existentes, sem copiar registros.

## Instalação

Confira o SHA-256 do ZIP e extraia. Em PowerShell administrativo, rode no servidor adequado para cada componente:

```powershell
.\instalar_ivb_empresa.ps1 -Empresa 5 -Componente Vendas -Preparado .\preparado
.\instalar_ivb_empresa.ps1 -Empresa 5 -Componente Principal -Preparado .\preparado
.\instalar_ivb_empresa.ps1 -Empresa 5 -Componente Auxiliar -Preparado .\preparado
```

Para uma DLL em caminho diferente em cada máquina, use o parâmetro `-FbClient`. O instalador guarda as credenciais de serviço com DPAPI e ACL privativa, cria um token exclusivo e imprime somente o hash para cadastrar no servidor web. Não reutilize credenciais de outra empresa. A instalação falha se o serviço ou suas pastas já existirem.

## Conferência dos cadastros (empresas 2 em diante)

Antes de instalar Principal, aplique os dois SQL preparados e confira que a máquina principal alcança os dois bancos pelos hosts do perfil. Use o console interativo. O instalador solicita separadamente as senhas administrativas de cada Firebird, sem armazená-las. Não crie as contas de conferência manualmente.

O instalador valida identidades, códigos Firebird e colunas antes de criar os leitores exclusivos SD_IVB_E<ID>_P_CONF e SD_IVB_E<ID>_A_CONF. Concede SELECT apenas nas views de conferência filtradas por empresa e na identificação de escopo. As senhas geradas ficam em conferencia-v1.dpapi sob ProgramData na pasta privada do principal com sufixo -Secrets. O auxiliar não precisa de credenciais de conferência locais.

Os bancos confirmam separadamente. Se houver falha antes do registro do serviço, preserve a pasta de segredos, corrija a causa e repita com o mesmo perfil. Não substitua contas existentes. A validação usa os leitores reais nos dois lados, sem consultar pedidos nem alterar registros comerciais. O serviço principal repete essa verificação no início e em --conferir.

## Validação antes de liberar

1. Publique o código web compatível. Configure o ambiente privado com os três hashes emitidos, os endereços e códigos Firebird de cada lado. Cadastre a empresa na lista de empresas habilitadas, mantendo **Cadastros em N** e **sem** o marcador web de Vendas. Não conceda acesso a operadores nessa etapa.
2. Crie `empresa-<ID>/vendas` sob `IVB_EMPRESAS_DIR`, fora da raiz web e sem links simbólicos, para o controle de habilitação. A fila e o histórico de Vendas ficam no MySQL, separados por empresa. Cadastros usa as tabelas `ivb_cadastros_execucoes` e `ivb_cadastros_partes` separadas por empresa.
3. Rode `conferir_ivb_empresa.ps1 -Empresa 5 -Componente Vendas` e repita para `Principal` e `Auxiliar`. Essa verificação usa transações de leitura e o HTTPS autenticado, sem retirar pedidos. Confira empresa, lado e `fila_consultada=false`.
4. Só após validar e autorizar a ativação: configure os parâmetros no painel como Master, verifique que não há pedidos ativos, crie `execucao-manual.habilitada` na pasta privada de cada serviço e inicie apenas os três serviços da empresa. Habilite o canal web de Cadastros (`IVB_E<ID>_CADASTROS_EXECUCAO=S`) e o de Vendas (arquivo `manual.habilitado` na pasta privada de vendas). Cadastros/Vendas ficam inicialmente só para Master; para autorizar o uso por Operador, ajuste as permissões e libere `IVB_E<ID>_OPERADORES=S` separadamente.

Nenhuma etapa de validação dispara uma integração. Em caso de dúvida, mantenha os canais desabilitados. Não copie perfis, filas ou diários de outra empresa.
