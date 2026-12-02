# Monitor de leitura dos conectores IVB

O monitor nao consome fila nem executa a integracao. Cada conector consulta
somente o proprio Firebird por localhost, com a conta de leitura do seu lado.
Confere o caminho do banco e o modo somente leitura da transacao. Envia
somente o resultado e, em caso de sucesso, o caminho confirmado, via HTTPS.

## Ativacao manual do piloto

1. Publicar o receptor `modulos/fechamentodecaixa/ivb_monitor.php` e sua
   biblioteca. Uma requisicao POST por HTTPS sem credencial deve receber 403,
   nao um redirecionamento para login. A leitura no painel requer sessao Master
   com acesso a configuracao da empresa.
2. No ambiente do SuperDunga, usar `php scripts/ivb_monitor_instalar.php --schema`
   no banco aprovado para o piloto. Separar dois tokens aleatorios de 32 bytes,
   em hexadecimal, exclusivos do monitor; guardar cada token somente no cofre
   do respectivo conector. Registrar o SHA-256 do **texto hexadecimal** de cada
   token usando `php scripts/ivb_monitor_instalar.php 1 principal HASH` e, para
   o outro, `php scripts/ivb_monitor_instalar.php 1 auxiliar HASH`.
   O instalador nao substitui credenciais existentes.
3. No pacote do conector de leitura de cada servidor, incluir
   `monitor_conexao_ivb.py` ao lado de `conector_prontidao_ivb.py`, com as mesmas
   dependencias. Usar o mesmo ambiente Python, conta de leitura, DLL e arquivo
   local do conector. Disponibilizar o novo segredo na variavel de processo
   `IVB_MONITOR_TOKEN`; nao reutilizar o token da previa nem registrar senhas.
4. Executar **uma vez** `python -B monitor_conexao_ivb.py principal --empresa 1`
   no principal e `python -B monitor_conexao_ivb.py auxiliar --empresa 1` no
   auxiliar. Somente HTTP 204 confirma o recebimento. Comparar o estado e
   horario dos dois lados na configuracao, sem usar um POST sintetico.
5. Habilitar repeticao a cada 5 minutos apenas depois das duas confirmacoes reais.
   Nao alterar as tarefas de espelhamento fiscal nem habilitar a fila de vendas.

## Interpretacao no painel

- **Nao configurado / aguardando primeiro sinal:** respectivamente sem credencial
  provisionada para esse lado ou com credencial, mas ainda sem resultado.
- **Leitura confirmada / falha na leitura:** resultado informado pelo conector.
  Falha nao apaga o ultimo caminho confirmado.
- **Sem resposta recente:** passaram mais de 10 minutos desde o ultimo informe.
  Ausencia de sinal nao e diagnostico de banco fora do ar.
- **Monitor indisponivel:** o painel nao conseguiu obter o estado. Recibos de
  testes manuais anteriores nao contam como sinal do monitor.
