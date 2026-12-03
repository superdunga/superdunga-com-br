"""Generate an offline, company-scoped IVB profile, maps and Firebird SQL."""

import argparse
import json
import ntpath
from pathlib import Path
import re
from zipfile import ZipFile

from coletar_carga_ivb import colunas_origem
from gerar_previa_cadastros_ivb import codigo_empresa
from gravar_cadastros_producao_ivb import contratos_config, permissoes, role_cadastro
from gravar_documentos_producao_ivb import contratos_documentos, role_documentos
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from planejar_vendas_producao_ivb import role_leitura_vendas
from plano_cadastros_manual_ivb import selecionar
from preparar_permissoes_vendas_e1 import instrucoes


def usuarios(empresa, lado):
    lado = 'P' if lado == 'principal' else 'A'
    prefixo = f'SD_IVB_E{codigo_empresa(empresa)}_{lado}'
    return {k: f'{prefixo}_{k.upper()}' for k in ('vro', 'vrw', 'crw', 'cro')}


def comandos(lado, empresa, codigo, mapa, vendas, config):
    u = usuarios(empresa, lado)
    contrato = contratos_config(mapa, config)
    yield from instrucoes(lado, vendas, contratos_documentos(mapa, vendas), empresa=empresa, codigo_firebird=codigo)
    yield from permissoes(lado, contrato, empresa=empresa, codigo_firebird=codigo)
    yield f"GRANT {role_leitura_vendas(empresa)} TO USER {u['vro']}"
    yield f"GRANT {role_documentos(lado, empresa)} TO USER {u['vrw']}"
    yield f"GRANT {role_cadastro(lado, empresa)} TO USER {u['crw']}"
    escopo = f'SD_IVB_VR_E{empresa}_EMPRESA'
    yield f'CREATE VIEW {escopo} AS SELECT CAST({codigo} AS INTEGER) AS EMPRESA FROM RDB$DATABASE'
    for role in (role_leitura_vendas(empresa), role_documentos(lado, empresa), role_cadastro(lado, empresa)):
        yield f'GRANT SELECT ON {escopo} TO ROLE {role}'
    if lado == 'principal':
        yield f"GRANT SELECT ON {escopo} TO USER {u['cro']}"
        for spec, chaves, marcar in selecionar(mapa, config):
            if not marcar:
                continue
            tabela = spec['tabela']
            colunas = ', '.join(colunas_origem(spec, *chaves, 'REGIMPORT', 'REGSTAMP'))
            view = f'SD_IVB_L_E{empresa}_{tabela}'
            yield f"CREATE VIEW {view} AS SELECT {colunas} FROM {tabela} WHERE EMPRESA={codigo} AND REGIMPORT='N'"
            yield f"GRANT SELECT ON {view} TO USER {u['cro']}"


def preparar(jar, perfil, config, saida):
    empresa = codigo_empresa(perfil['empresa'])
    if empresa == 1:
        raise ValueError('Use o instalador legado para o Armazem.')
    if config.get('IntegraAuto') != 'N' or config.get('IntegraCadastros') != 'S':
        raise ValueError('Configure cadastros manuais antes de gerar o pacote.')
    if set(perfil) != {'empresa', 'computador', 'fbclient', 'bancos'} or set(perfil['bancos']) != {'principal', 'auxiliar'}:
        raise ValueError('Perfil incompleto ou com campos inesperados.')
    if not re.fullmatch(r'[A-Za-z0-9-]{1,63}', perfil['computador']):
        raise ValueError('Nome do computador de vendas invalido.')
    if not re.fullmatch(r'[A-Za-z]:\\[^"\r\n]+\.dll', perfil['fbclient'], re.I):
        raise ValueError('Caminho da biblioteca Firebird invalido.')
    with ZipFile(jar) as arquivo:
        mapa = mapear(arquivo, incluir_opcionais=True)
        vendas = mapear_vendas(arquivo)
    sql = {}
    enderecos = set()
    for lado, parametro in (('principal', 'EmpOrigem'), ('auxiliar', 'EmpDestino')):
        banco = perfil['bancos'][lado]
        if set(banco) != {'host', 'caminho', 'codigo_empresa', 'identidade'}:
            raise ValueError('Informe somente host, caminho, codigo e identidade do banco.')
        if (codigo_empresa(banco['codigo_empresa']) != codigo_empresa(config[parametro])
                or not re.fullmatch(r'[0-9a-f]{64}', banco['identidade'])
                or not re.fullmatch(r'[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?', banco['host'])
                or not re.fullmatch(r'[A-Za-z]:\\[^"\r\n]+\.FDB', banco['caminho'], re.I)):
            raise ValueError('Conexao Firebird invalida ou fora do config.')
        host = banco['host'].lower()
        endereco = ('localhost' if host == '127.0.0.1' else host, ntpath.normcase(ntpath.normpath(banco['caminho'])))
        if endereco in enderecos:
            raise ValueError('Principal e auxiliar devem ser distintos.')
        enderecos.add(endereco)
        u = usuarios(empresa, lado)
        banco.update(usuario_leitura=u['vro'], usuario_escrita=u['vrw'])
        sql[lado] = list(comandos(lado, empresa, codigo_empresa(banco['codigo_empresa']), mapa, vendas, config))
    perfil['empresa'] = empresa
    perfil['tabelas_cadastros'] = [spec['tabela'] for spec, _, marcar in selecionar(mapa, config) if marcar]
    if not perfil['tabelas_cadastros']:
        raise ValueError('Selecione ao menos um cadastro no config aprovado.')
    perfil['url'] = 'https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_producao_agente.php'
    saida.mkdir(exist_ok=False)
    for nome, dados in (('perfil.json', perfil), ('mapa-cadastros.json', mapa), ('mapa-vendas.json', vendas)):
        (saida / nome).write_text(json.dumps(dados, ensure_ascii=True, indent=2) + '\n', encoding='ascii')
    for lado, statements in sql.items():
        with (saida / f'{lado}.sql').open('x', encoding='ascii', newline='\n') as arquivo:
            arquivo.write('SET BAIL ON;\nSET AUTODDL OFF;\nSET TERM ^ ;\n')
            arquivo.writelines(f'{stmt}^\n' for stmt in statements)
            arquivo.write('SET TERM ; ^\nCOMMIT;\n')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for chave in ('jar', 'perfil', 'config', 'saida'):
        parser.add_argument(chave, type=Path)
    args = parser.parse_args()
    ler = lambda p: json.loads(p.read_text(encoding='utf-8-sig'))
    preparar(args.jar, ler(args.perfil), ler(args.config), args.saida)


if __name__ == '__main__':
    main()
