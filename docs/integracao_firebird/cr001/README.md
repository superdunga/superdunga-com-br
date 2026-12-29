# Espelho da CR001

A origem 1 do Armazem corresponde a empresa 1. No Emporio, 1 corresponde a 4 e 6 a 5.
As cargas completa, incremental e de sete dias usam o receptor existente.
A chave de destino e (EMPRESA, CRCONTADOR).

O espelho passa de 47 para 179 colunas: 162 da origem e 17 locais.
CONTROLE, USERALT e DTALT ja existiam. CBCONTADOR continua local.
IDENTIFICADORBOLETOBANCO, WHATSAPPENVIADO, BOLETOVERSAO, DTENVIOWHATSAPP e
VALORBYTE so sao enviados quando existem na origem. Ausencia nao sobrescreve valor.
Os controles locais continuam sujeitos as regras anteriores de conciliacao e exclusao.
Um conflito com CONTROLE textual local interrompe o lote para investigacao.

## Publicacao planejada

1. Em janela de manutencao, suspender os agendamentos e aguardar as cargas em andamento.
2. Fazer backup e confirmar o esquema inicial de 47 colunas. Aplicar ampliar_cr001.sql uma unica vez.
3. Atualizar o receptor PHP e os scripts das duas origens antes de retomar os envios.
4. Executar a completa para preencher o historico das tres empresas, conferir amostras e controles locais.
5. Retomar agendamentos e conferir a incremental e a janela de sete dias.
Em caso de falha manter os agendamentos suspensos e avaliar a restauracao coordenada do backup e dos scripts.

Teste local com banco descartavel: python -B docs/integracao_firebird/armazem/integracao_superdunga/test_mariadb_janela.py
