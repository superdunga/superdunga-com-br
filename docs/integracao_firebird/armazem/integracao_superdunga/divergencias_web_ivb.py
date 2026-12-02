"""Publish the local IVB result for the divergence card without a manual upload."""

from contextlib import ExitStack, closing
from datetime import datetime, timezone
from decimal import Decimal

from consultar_estoque_ivb_auxiliar import SQL_ESTOQUE_IVB
from consultar_substitutos_ivb import ESTOQUE, SQL_ITENS, sugerir
from controle_lote_vendas_ivb import salvar_json
from homologar_cadastros_ivb import caminhos_copias
from parametros_vendas_ivb import data_inicial_vendas, parametros_vendas


ARQUIVO = 'divergencias-web.json'
MOTIVOS_ESTOQUE = {'saldo_insuficiente', 'produto_ausente', 'saldo_indisponivel'}


def publicar_divergencias(fdb, auxiliar, fim, parametros, resultado):
    pasta, (principal, destino) = caminhos_copias(auxiliar.parent)
    if destino != auxiliar:
        raise ValueError('Destino de homologacao invalido.')
    config = parametros_vendas(parametros)
    agora = datetime.now(timezone.utc).isoformat()
    situacao = resultado['situacao']
    lote = {
        'formato': 'superdunga-ivb-divergencias-v1', 'empresa': 1, 'somente_leitura': True,
        'gravacao_producao': False, 'gerado_em': agora, 'inicio': data_inicial_vendas(config).isoformat(),
        'fim': fim.isoformat(), 'situacao_execucao': situacao, 'notas': [], 'vendas': [],
    }
    previa = resultado.get('vendas') or resultado.get('previa_vendas') or {}
    pendentes = [v for v in previa.get('vendas', []) if v['situacao'] == 'pendente_revisao']
    if pendentes:
        with ExitStack() as pilha:
            cursores = []
            for caminho in (principal, destino):
                con = pilha.enter_context(closing(fdb.connect(dsn=str(caminho), user='SYSDBA',
                                                              charset='UTF8', no_db_triggers=True)))
                con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
                cursores.append(pilha.enter_context(closing(con.cursor())))
            origem, alvo = cursores
            sugestoes = {}
            for venda in pendentes:
                numero = venda['venda_origem']
                data, cm = origem.execute('SELECT DTVENDA, CMCONTADOR FROM EST007 '
                                          'WHERE EMPRESA=1 AND VENDACONTADOR=?', (numero,)).fetchone()
                itens = [[(p or '').strip(), str(q) if q is not None else None]
                         for p, q in origem.execute(SQL_ITENS, (1, numero))]
                codigo = venda.get('produto')
                motivo = venda.get('motivo') or 'revisao'
                item = {'motivo': motivo, 'produto': codigo or '', 'quantidade_venda': venda.get('quantidade'),
                        'saldo_apos_vendas_anteriores_do_lote': venda.get('saldo')}
                if motivo in MOTIVOS_ESTOQUE and codigo:
                    saldo = alvo.execute(SQL_ESTOQUE_IVB, (1, codigo)).fetchone()
                    if saldo:
                        item['descricao_auxiliar'] = (saldo[0] or '').strip()
                        item['saldo_atual'] = str(saldo[1]) if saldo[1] is not None else None
                    if venda.get('quantidade') and config['VerificarEstoque'] == 'S':
                        chave = (codigo, Decimal(venda['quantidade']))
                        if chave not in sugestoes:
                            sugestoes[chave] = sugerir(alvo, *chave)
                        item['substituto_ivb'] = sugestoes[chave]
                lote['vendas'].append({
                    'venda': numero, 'data': data.isoformat(), 'cm': cm, 'situacao': 'pendente_revisao',
                    'itens_lote': itens, 'venda_auxiliar': None, 'divergencias': [item],
                })
            lote['catalogo_substitutos'] = [
                [codigo.strip(), (descricao or '').strip(), str(saldo)]
                for codigo, descricao, saldo in alvo.execute(
                    f'SELECT E.CODPRODUTO, E.DESCPRODUTO, {ESTOQUE} '
                    'FROM EST004 E WHERE E.EMPRESA=1 ORDER BY E.CODPRODUTO')
                if codigo and saldo is not None and saldo > 0
            ]
        lote.update(itens_lote_consultados=True, vendas_auxiliares_conferidas=True, substitutos_consultados_em=agora)
    salvar_json(pasta / ARQUIVO, lote)
    return agora
