# Espelho armazem_cr003

Somente leitura no LJ, sem baixas. Usa os mesmos processos da CR001, sem
novo agendamento, receptor ou fila. Armazem 1 -> 1; Emporio 1 -> 4 e 6 -> 5.
A chave no destino e EMPRESA + QTCRCONTADOR. CRCONTADOR pode ser nulo.

- Completa: todos os campos, blocos de 1000 e foto de ativos por DTREC
  nos ultimos 60 dias. Foto vazia nao autoriza exclusao.
- Incremental: REGSTAMP com fracao e releitura da fronteira, via upsert.
- Sete dias: janela7.json, DTREC ou REGSTAMP, mesma rota assinada.

A versao anterior do LJ retorna 42 campos. A nova inclui BAIXADODEVCRED.
O receptor aceita a ausencia apenas dessa coluna, sem condicao por empresa.
Apos atualizar o LJ, a proxima completa cobre tambem o historico sem novo REGSTAMP.
Os quatro controles de exclusao/presenca pertencem somente ao espelho.

Implantacao futura: criar a tabela com armazem_cr003.sql em base sem espelho
anterior. Publicar os receptores e ultimo_regstamp.php antes do mapa novo;
depois atualizar APIs, remetentes e mapas locais dos principais.
Nao aplicar o CREATE sobre uma tabela experimental existente.
