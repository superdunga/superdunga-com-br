"""Sem argumentos para simular; --aplicar para enviar."""
import argparse
from contextlib import closing
from datetime import datetime, timedelta, timezone
import hashlib
import json
import logging
from logging.handlers import RotatingFileHandler
from pathlib import Path
import socket
import subprocess
import sys
import time

BASE = Path(__file__).resolve().parent
HOST = socket.gethostname().upper()
EMPORIO = HOST == "SRVEMPORIODUNGA"
PARES = ((1, 4), (6, 5)) if EMPORIO else ((1, 1),)
URL = "https://www.superdunga.com.br/modulos/tesouraria/receber_janela7.php"
BR = timezone(timedelta(hours=-3))


def janela(hoje):
    return (hoje - timedelta(days=6)).isoformat(), (hoje + timedelta(days=1)).isoformat()


def sql_tabela(nome, regra, periodo, origem=1):
    if origem not in (1, 6):
        raise ValueError("Origem invalida")
    args = []

    def faixa(campo):
        args.extend(periodo)
        return f"({campo} >= ? AND {campo} < ?)"

    filtros = [faixa("m." + campo) for campo in regra[0]]
    if len(regra) == 3:
        pai, pk, fk, data = regra[2]
        filtros.append(f"EXISTS (SELECT 1 FROM {pai} p WHERE p.EMPRESA=m.EMPRESA "
                       f"AND p.{pk}=m.{fk} AND {faixa('p.' + data)})")
    colunas = "m.*"
    extra = ""
    if nome == "est008":
        extra = " AND m.ITEMVENDACONTADOR >= 55908" if origem == 1 else " AND m.ITEMVENDACONTADOR >= 1"
    if nome == "zconfig005":
        colunas = "m.EMPRESA,m.CODUSER,m.NOMEUSER,m.DESATIVADO,m.CODCX,m.REGSTAMP"
        extra = " AND m.DESATIVADO='0'"
    return f"SELECT {colunas} FROM {nome} m WHERE m.EMPRESA={origem}{extra} AND (" + " OR ".join(filtros) + ")", args


def ler(con, nome, regra, periodo, converter, origem=1, destino=1):
    from fdb.ibase import isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait
    con.begin(tpb=bytes((isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait)))
    try:
        cur = con.cursor()
        cur.execute(*sql_tabela(nome, regra, periodo, origem))
        campos = [c[0].strip() for c in cur.description]
        if nome in ("cr001", "cr003"):
            from decimal import Decimal

            def converter_cr(valor):
                if isinstance(valor, Decimal):
                    return format(valor, "f")
                if isinstance(valor, datetime):
                    return valor.strftime("%Y-%m-%d %H:%M:%S.%f")
                return converter(valor)

            dados = [dict(zip(campos, map(converter_cr, linha))) for linha in cur]
        else:
            dados = [dict(zip(campos, map(converter, linha))) for linha in cur]
        if any(d["EMPRESA"] != origem for d in dados):
            raise ValueError("Empresa inesperada")
        if destino != origem:
            for d in dados:
                d["EMPRESA"] = destino
                for k, v in d.items():
                    if isinstance(v, float) and v.is_integer():
                        d[k] = int(v)
        return dados
    finally:
        con.rollback()


def serializar(obj):
    return json.dumps(obj, separators=(",", ":"), allow_nan=False).encode()


def lotes(dados):
    lote, tamanho = [], 0
    for row in dados:
        n = len(serializar(row)) + 1
        if n > 850000:
            raise ValueError("Registro maior que o limite")
        if len(lote) >= 500 or tamanho + n > 850000:
            yield lote
            lote, tamanho = [], 0
        lote.append(row)
        tamanho += n
    if lote:
        yield lote


def assinar(corpo):
    cmd = r"""$ErrorActionPreference='Stop'
    $p = New-Object Security.Cryptography.CspParameters(24)
    $p.KeyContainerName = 'SuperDunga-J7-E1'
    $p.Flags = [Security.Cryptography.CspProviderFlags]::UseExistingKey
    $rsa = [Security.Cryptography.RSACryptoServiceProvider]::new($p)
    try {
        $hash = [Convert]::FromBase64String([Console]::ReadLine())
        [Convert]::ToBase64String($rsa.SignHash($hash,'2.16.840.1.101.3.4.2.1'))
    } finally { $rsa.Dispose() }"""
    if EMPORIO:
        cmd = cmd.replace("SuperDunga-J7-E1", "SuperDunga-J7-Emporio")
    import base64
    digest = base64.b64encode(hashlib.sha256(corpo).digest())
    return subprocess.check_output(["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", cmd],
                                   input=digest+b"\n", creationflags=subprocess.CREATE_NO_WINDOW,
                                   timeout=20).decode("ascii").strip()


def enviar(sessao, chave, contexto, acao, nome="", dados=()):
    corpo = serializar(dict(contexto, ts=int(time.time()), acao=acao, tabela=nome,
                            total=len(dados), dados=dados))
    if len(corpo) > 900000:
        raise ValueError("Foto excedeu o limite; nenhuma exclusao enviada")
    assinatura = chave(corpo)
    resp = sessao.post(URL, data=corpo, headers={"X-SD-J7": assinatura,
                        "Content-Type": "application/json"}, timeout=(8, 90), allow_redirects=False)
    if resp.status_code != 200:
        raise RuntimeError(f"{nome} {acao}: HTTP {resp.status_code}")
    result = resp.json()
    if result.get("status") != "ok":
        raise RuntimeError(f"{nome} {acao} recusado")
    if acao != "validar" and result.get("processados", result.get("total_ids_recebidos")) != len(dados):
        raise RuntimeError(f"{nome} {acao}: contagem divergente")
    return result


def processar(nome, regra, dados, postar):
    ids = [[r[k] for k in regra[1]] for r in dados] if regra[1] else []
    if ids and (len(set(map(tuple, ids))) != len(ids) or
                any(v is None or not str(v).strip() for row in ids for v in row)):
        raise ValueError(f"{nome}: chave invalida ou repetida")
    if len(serializar(ids)) > 890000:
        raise ValueError(f"{nome}: foto muito grande")
    for lote in lotes(dados):
        if postar:
            postar("dados", nome, lote)
    if ids and postar:
        resposta = postar("ativos", nome, ids)
        logging.info("%s ausentes confirmados=%s", nome, resposta.get("marcados_excluidos",
                     resposta.get("marcados_deletados", 0)))
    logging.info("%s registros=%d%s", nome, len(dados), "" if dados else " sem foto; exclusoes ignoradas")


def verificar_concorrencia():
    # Rotinas antigas nao conhecem o lock desta tarefa. Ceder a vez nos limites de tabela.
    cmd = r"""$ErrorActionPreference='Stop'
    $ativos = Get-CimInstance Win32_Process -Filter "Name='python.exe' OR Name='pythonw.exe'"
    foreach ($p in $ativos) {
        if ($p.CommandLine -match '(?i)(enviar_dados|sincronizar_estoque_calculado|atualizar_produtos_firebird)\.py\b') { exit 2 }
    }
    exit 0"""
    result = subprocess.run(["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", cmd],
                            creationflags=subprocess.CREATE_NO_WINDOW, timeout=20)
    if result.returncode == 2:
        raise RuntimeError("Ciclo adiado: sincronizacao anterior ativa")
    result.check_returncode()


def executar(aplicar, validar, origem, destino):
    import requests
    sys.path.insert(0, str(BASE) if EMPORIO else r"C:\xampp\htdocs")
    from firebird_teste import conectar, tratar_valor
    arquivo = BASE / "janela7.json"
    if not arquivo.exists():
        arquivo = BASE.parents[3] / "modulos/tesouraria/janela7.json"
    mapa = json.loads(arquivo.read_text(encoding="utf-8"))
    inicio, fim = janela(datetime.now(BR).date())
    ctx = dict(empresa=destino, origem=origem, inicio=inicio, fim=fim,
               mapa=hashlib.sha256(serializar(mapa)).hexdigest())
    logging.info("Firebird %d -> SuperDunga %d", origem, destino)
    logging.info("Inicio %s ate %s (exclusivo) aplicar=%s", inicio, fim, aplicar)
    with requests.Session() as s:
        postar = None
        if aplicar or validar:
            chave = assinar
            retorno = enviar(s, chave, ctx, "validar")
            if (retorno.get("inicio"), retorno.get("fim")) != (inicio, fim):
                raise RuntimeError("Janela nao confirmada")

        if aplicar:
            def postar(acao, nome, dados):
                return enviar(s, chave, ctx, acao, nome, dados)

        with closing(conectar()) as con:
            for nome, regra in mapa.items():
                if aplicar:
                    verificar_concorrencia()
                logging.info("Lendo %s", nome)
                ctx["leitura"] = int(time.time())
                registros = ler(con, nome, regra, (inicio, fim), tratar_valor, origem, destino)
                processar(nome, regra, registros, postar)


def ciclo(aplicar, validar):
    for origem, destino in PARES:
        executar(aplicar, validar, origem, destino)
    # Os saldos sao recalculados pela incremental e pela completa diaria.
    logging.info("Concluido")


def main():
    import msvcrt
    parser = argparse.ArgumentParser()
    grupo = parser.add_mutually_exclusive_group()
    grupo.add_argument("--aplicar", action="store_true")
    grupo.add_argument("--validar", action="store_true")
    args = parser.parse_args()
    if HOST != "SRVARM" and not EMPORIO:
        raise SystemExit("Servidor nao autorizado")
    logs = BASE / "logs"
    logs.mkdir(exist_ok=True)
    with (logs / "janela7.lock").open("a+b") as lock:
        lock.seek(0)
        msvcrt.locking(lock.fileno(), msvcrt.LK_NBLCK, 1)
        handlers = [RotatingFileHandler(logs / "janela7.log", maxBytes=2000000,
                                        backupCount=5, encoding="utf-8")]
        if sys.stderr:
            handlers.append(logging.StreamHandler())
        logging.basicConfig(level=logging.INFO, format="%(asctime)s %(message)s", handlers=handlers)
        try:
            ciclo(args.aplicar, args.validar)
        except Exception as exc:
            logging.error("Falha %s %s", type(exc).__name__, str(exc) if type(exc) is RuntimeError else "")
            return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
