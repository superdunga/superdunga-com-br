"""Report pending company 1 purchases and CT-e without writing to Firebird."""

import argparse
import io
import json
import os
from collections import Counter
from contextlib import closing, redirect_stdout
from datetime import datetime, timezone
from pathlib import Path

from coletar_carga_ivb import coletar_carga_ivb
from consultar_estoque_ivb_auxiliar import DSN_AUXILIAR_ARMAZEM
from montar_carga_ivb import montar_botao_cadastros
from parametros_entradas_ivb import PARAMETROS_ENTRADAS
from planejar_carga_ivb import selecionar_cadastros_opcionais


def relatorio_entradas(mapa, snapshot, parametros):
    plano = montar_botao_cadastros(mapa, snapshot, parametros=parametros)
    grupos = {'seriam_importados': [], 'dependem_de_cadastro': [], 'ja_existem_no_auxiliar': [], 'bloqueados': []}
    situacoes = {'montada_offline': 'seriam_importados',
                 'ja_existe_no_auxiliar': 'ja_existem_no_auxiliar', 'revisar': 'bloqueados'}
    fontes = (
        (snapshot['compras'], 'nota', 'COMPRACONTADOR'),
        (snapshot['fretes'], 'frete', 'FRETECONTADOR'),
    )
    produtos_auxiliar = snapshot.get('produtos_auxiliar_compras')
    produtos_planejados = {str(r['destino']['campos']['CODPRODUTO']).strip()
                           for r in plano['etapas'][0]['registros'] if r['destino']['tabela'] == 'EST004'
                           and parametros.get('IntegraCadastros', 'S') == 'S'
                           and parametros.get('ImportProduto', 'S') == 'S'}
    for etapa, (entradas, campo, id_origem) in zip(plano['etapas'][1:], fontes, strict=True):
        dados = {entrada[campo][id_origem]: entrada for entrada in entradas}
        for registro in etapa['registros']:
            if registro.get('situacao') == 'fora_dos_criterios' or registro.get('tipo_registro') == 'fornecedor_pontual':
                continue
            entrada = dados[registro['origem']]
            documento = entrada[campo]
            destino = registro.get('destino', [])
            contas = Counter(linha['tabela'] for linha in destino)
            financeiro = {t: [linha[k] for linha in entrada['financeiro'].get(t, [])]
                          for t, k in [('CP001', 'CPCONTADOR'), ('BNC001', 'MOVCONTADOR')] if contas[t]}
            data = documento.get('DTCOMPRA') or documento.get('DTEMISSAO')
            tipo = str(documento.get('TIPONOTA') or 'CT-e').strip()
            grupo = situacoes[registro['situacao']]
            motivo = registro.get('motivo')
            pendencias = []
            if tipo == 'RV' and produtos_auxiliar is not None and grupo == 'seriam_importados':
                produtos = {str(i['PRODUTO']).strip() for i in entrada['itens'] if i.get('PRODUTO') is not None
                            and str(i['PRODUTO']).strip()}
                pendencias = [{'codigo': c, 'previsto_nos_cadastros': c in produtos_planejados}
                              for c in sorted(produtos - produtos_auxiliar)]
                if pendencias:
                    if all(p['previsto_nos_cadastros'] for p in pendencias):
                        grupo, motivo = 'dependem_de_cadastro', 'produto_aguarda_carga_de_cadastros'
                    else:
                        grupo, motivo = 'bloqueados', 'produto_ausente_sem_cadastro_previsto'
            grupos[grupo].append({
                'tipo': tipo, 'origem': registro['origem'],
                'documento': str(documento.get('NUMDOC') or '').strip(),
                'data': data.isoformat() if data else None,
                'auxiliar': registro.get('compra_auxiliar', registro.get('frete_auxiliar')),
                'motivo': motivo, 'ocorrencias': registro.get('ocorrencias', []),
                'produtos_pendentes': pendencias,
                'alertas': registro.get('alertas', []),
                'itens': contas['EST006'] + contas['EST022'],
                'financeiro': financeiro,
            })
    return {
        'empresa': 1, 'somente_leitura': True, 'gerado_em': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'parametros': {chave: parametros[chave] for chave in PARAMETROS_ENTRADAS},
        'lote': ('bloqueado_sem_gravacao' if grupos['bloqueados'] else
                 'aguarda_cadastros' if grupos['dependem_de_cadastro'] else 'sem_bloqueios_no_plano'),
        'totais': {grupo: dict(Counter(linha['tipo'] for linha in linhas)) for grupo, linhas in grupos.items()},
        **grupos,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--mapa', type=Path, required=True)
    parser.add_argument('--config', type=Path, required=True)
    parser.add_argument('--saida', type=Path, required=True)
    args = parser.parse_args()
    config = json.loads(args.config.read_text(encoding='utf-8-sig'))
    if config.get('formato') != 'superdunga-ivb-config-homologacao-v1' or config.get('empresa') != 1:
        parser.error('Configuracao esperada da empresa 1.')
    parametros = config['parametros']
    mapa = selecionar_cadastros_opcionais(json.loads(args.mapa.read_text(encoding='utf-8-sig')), parametros)
    import fdb
    with redirect_stdout(io.StringIO()):
        from firebird_teste import conectar

    senha = os.environ.pop('IVB_AUDITORIA_TEMP', None)
    if not senha:
        parser.error('Credencial do auxiliar nao fornecida ao processo.')
    with closing(conectar()) as principal, closing(fdb.connect(
            dsn=DSN_AUXILIAR_ARMAZEM, user='SYSDBA', password=senha, charset='UTF8')) as auxiliar:
        snapshot = coletar_carga_ivb(principal, auxiliar, mapa, parametros=parametros, auditar_produtos=True)
    relatorio = relatorio_entradas(mapa, snapshot, parametros)
    with args.saida.open('x', encoding='utf-8') as f:
        json.dump(relatorio, f, ensure_ascii=True, indent=2)
    print(json.dumps({chave: relatorio[chave] for chave in ('gerado_em', 'lote', 'totais')}, ensure_ascii=True))
    print(f'Relatorio salvo: {args.saida}')


if __name__ == '__main__':
    main()
