"""Read-only Firebird API and mirror sender for auxiliary servers."""

import os
import base64
import sys
import argparse
import json
import re
import uuid
from datetime import date, datetime, time, timedelta
from decimal import Decimal
from pathlib import Path

from firebird.driver import connect, driver_config
from flask import Flask, jsonify, request

app = Flask(__name__)
TABLES = {
    "est007_auxiliar": ("EST007", "VENDACONTADOR"),
    "est026_auxiliar": ("EST026", "NFCONTADOR"),
    "est008_auxiliar": ("EST008", None),
    "est027_auxiliar": ("EST027", None),
    "cr001_auxiliar": ("CR001", None),
    "bnc001_auxiliar": ("BNC001", None),
}
MAPPINGS = {"armazem": [(1, 1)], "emporio": [(1, 4), (6, 5)]}


def firebird_connection():
    database = os.environ.get("AUXILIAR_FIREBIRD_DSN")
    user = os.environ.get("AUXILIAR_FIREBIRD_USER")
    password = os.environ.get("AUXILIAR_FIREBIRD_PASSWORD")
    client = os.environ.get("AUXILIAR_FIREBIRD_CLIENT")
    if not all((database, user, password, client)):
        raise RuntimeError("Conexao Firebird nao configurada")
    driver_config.fb_client_library.value = client
    driver_config.server_defaults.host.value = "localhost"
    driver_config.db_defaults.charset.value = "UTF8"
    return connect(database, user=user, password=password)


def allowed_companies():
    source = os.environ.get("AUXILIAR_SOURCE", "").lower()
    return {"armazem": {1}, "emporio": {1, 6}}.get(source, set())


def convert(value):
    if hasattr(value, "read"):
        value = value.read()
    if isinstance(value, (datetime, date, time)):
        return value.isoformat(sep=" ") if isinstance(value, datetime) else value.isoformat()
    if isinstance(value, Decimal):
        return str(value)
    if isinstance(value, bytes):
        return "base64:" + base64.b64encode(value).decode("ascii")
    return value


def mysql_type(field_type, subtype, length, precision, scale, char_length):
    if field_type in (7, 8, 16) and subtype in (1, 2):
        digits = min(38, precision or 18)
        return f"DECIMAL({digits},{min(digits, abs(scale or 0))})"
    return {
        7: "SMALLINT", 8: "INT", 16: "BIGINT", 10: "DOUBLE", 27: "DOUBLE",
        12: "DATE", 13: "TIME", 35: "DATETIME", 23: "TINYINT",
        14: "LONGTEXT", 37: "LONGTEXT",
        261: "LONGTEXT",
    }.get(field_type, "LONGTEXT")


def mirror_keys(cursor, table):
    cursor.execute("""
        SELECT TRIM(s.RDB$FIELD_NAME)
        FROM RDB$RELATION_CONSTRAINTS c
        JOIN RDB$INDEX_SEGMENTS s ON s.RDB$INDEX_NAME = c.RDB$INDEX_NAME
        WHERE c.RDB$RELATION_NAME = ? AND c.RDB$CONSTRAINT_TYPE = 'PRIMARY KEY'
        ORDER BY s.RDB$FIELD_POSITION
    """, (table,))
    primary = [row[0] for row in cursor.fetchall()]
    keys = [key for key in primary if key != "EMPRESA"]
    if not keys or len(keys) > 7 or any(not re.fullmatch(r"[A-Z][A-Z0-9_]{0,63}", key) for key in keys):
        raise RuntimeError(f"Chave primaria nao suportada em {table}")
    return keys


@app.get("/schema/<table>")
def auxiliary_schema(table):
    if table not in TABLES:
        return jsonify(erro="Tabela invalida"), 404
    source_table, key = TABLES[table]
    connection = None
    try:
        connection = firebird_connection()
        cursor = connection.cursor()
        cursor.execute("""
            SELECT TRIM(rf.RDB$FIELD_NAME), f.RDB$FIELD_TYPE, f.RDB$FIELD_SUB_TYPE,
                   f.RDB$FIELD_LENGTH, f.RDB$FIELD_PRECISION, f.RDB$FIELD_SCALE,
                   f.RDB$CHARACTER_LENGTH
            FROM RDB$RELATION_FIELDS rf
            JOIN RDB$FIELDS f ON f.RDB$FIELD_NAME = rf.RDB$FIELD_SOURCE
            WHERE rf.RDB$RELATION_NAME = ?
            ORDER BY rf.RDB$FIELD_POSITION
        """, (source_table,))
        fields = [
            {"name": name.strip(), "type": mysql_type(field_type, subtype, length, precision, scale, char_length)}
            for name, field_type, subtype, length, precision, scale, char_length in cursor.fetchall()
        ]
        if key is not None:
            return jsonify(fields=fields)
        for field in fields:
            if field["type"] == "DATETIME":
                field["type"] = "DATETIME(4)"
            elif field["type"] == "TIME":
                field["type"] = "TIME(4)"
        keys = mirror_keys(cursor, source_table)
        types = {field["name"]: field["type"] for field in fields}
        if any(types.get(column) not in ("SMALLINT", "INT", "BIGINT") for column in keys):
            raise RuntimeError(f"Chave primaria nao numerica em {source_table}")
        return jsonify(fields=fields, keys=keys)
    except Exception:
        app.logger.exception("Falha na leitura do esquema %s", source_table)
        return jsonify(erro="Falha na leitura do esquema Firebird"), 500
    finally:
        if connection is not None:
            connection.close()


@app.get("/dados/<table>")
def auxiliary_rows(table):
    if table not in TABLES:
        return jsonify(erro="Tabela invalida"), 404
    source_table, key = TABLES[table]
    try:
        company = int(request.args.get("empresa", "0"))
        after = int(request.args.get("apos", "0")) if key is not None else request.args.get("cursor", "")
        limit = int(request.args.get("limite", "500"))
    except ValueError:
        return jsonify(erro="Parametros invalidos"), 400
    if company not in allowed_companies() or (key is not None and after < 0) or not 1 <= limit <= 1000:
        return jsonify(erro="Empresa ou paginacao invalida"), 400
    connection = None
    try:
        connection = firebird_connection()
        cursor = connection.cursor()
        if key is not None:
            cursor.execute(
                f"SELECT FIRST {limit} * FROM {source_table} "
                f"WHERE EMPRESA = ? AND {key} > ? ORDER BY {key}",
                (company, after),
            )
        else:
            keys = mirror_keys(cursor, source_table)
            conditions, params = [], [company]
            if after:
                parts = after.split(",")
                if len(parts) != len(keys) or any(not re.fullmatch(r"-?[0-9]{1,19}", part) for part in parts):
                    return jsonify(erro="Cursor invalido"), 400
                for i, column in enumerate(keys):
                    comparisons = [f"{k} = ?" for k in keys[:i]] + [f"{column} > ?"]
                    conditions.append("(" + " AND ".join(comparisons) + ")")
                    params.extend(map(int, parts[:i + 1]))
            predicates = " AND (" + " OR ".join(conditions) + ")" if conditions else ""
            order = ", ".join(keys)
            cursor.execute(f"SELECT FIRST {limit} * FROM {source_table} WHERE EMPRESA = ?{predicates} ORDER BY {order}", tuple(params))
        columns = [column[0] for column in cursor.description]
        rows = [dict(zip(columns, map(convert, row))) for row in cursor.fetchall()]
        return jsonify(rows=rows)
    except Exception:
        app.logger.exception("Falha na leitura de %s", source_table)
        return jsonify(erro="Falha na leitura do Firebird"), 500
    finally:
        if connection is not None:
            connection.close()


@app.get("/contagem/<table>")
def auxiliary_count(table):
    if table not in TABLES:
        return jsonify(erro="Tabela invalida"), 404
    source_table, _ = TABLES[table]
    try:
        company = int(request.args.get("empresa", "0"))
    except ValueError:
        return jsonify(erro="Empresa invalida"), 400
    if company not in allowed_companies():
        return jsonify(erro="Empresa invalida"), 400
    connection = None
    try:
        connection = firebird_connection()
        cursor = connection.cursor()
        cursor.execute(f"SELECT COUNT(*) FROM {source_table} WHERE EMPRESA = ?", (company,))
        return jsonify(count=int(cursor.fetchone()[0]))
    except Exception:
        app.logger.exception("Falha na contagem de %s", source_table)
        return jsonify(erro="Falha na contagem do Firebird"), 500
    finally:
        if connection is not None:
            connection.close()


def inspect_est026():
    connection = firebird_connection()
    try:
        cursor = connection.cursor()
        cursor.execute(
            "SELECT TRIM(RDB$FIELD_NAME) FROM RDB$RELATION_FIELDS "
            "WHERE RDB$RELATION_NAME = 'EST026' ORDER BY RDB$FIELD_POSITION"
        )
        columns = [row[0].strip() for row in cursor.fetchall()]
        print("CAMPOS:", len(columns), ", ".join(columns))
        if not columns:
            return
        cursor.execute(
            "SELECT TRIM(s.RDB$FIELD_NAME) FROM RDB$RELATION_CONSTRAINTS c "
            "JOIN RDB$INDEX_SEGMENTS s ON s.RDB$INDEX_NAME = c.RDB$INDEX_NAME "
            "WHERE c.RDB$RELATION_NAME = 'EST026' "
            "AND c.RDB$CONSTRAINT_TYPE = 'PRIMARY KEY' "
            "ORDER BY s.RDB$FIELD_POSITION"
        )
        print("CHAVE PRIMARIA:", [row[0].strip() for row in cursor.fetchall()])
        if "EMPRESA" in columns:
            cursor.execute("SELECT EMPRESA, COUNT(*) FROM EST026 GROUP BY EMPRESA ORDER BY EMPRESA")
            print("REGISTROS POR EMPRESA:", cursor.fetchall())
        else:
            cursor.execute("SELECT COUNT(*) FROM EST026")
            print("REGISTROS:", cursor.fetchone()[0])
    finally:
        connection.close()


def sync_auxiliary(table, selected_company, page_size):
    import requests
    from requests.adapters import HTTPAdapter
    from urllib3.util.retry import Retry

    source = os.environ.get("AUXILIAR_SOURCE", "").lower()
    mappings = [pair for pair in MAPPINGS.get(source, []) if selected_company in (None, pair[0])]
    if not mappings:
        raise RuntimeError("Empresa nao mapeada para este servidor auxiliar")
    token = os.environ.get("AUXILIAR_SYNC_TOKEN")
    if not token:
        raise RuntimeError("AUXILIAR_SYNC_TOKEN nao configurado")
    receiver = os.environ.get(
        "AUXILIAR_RECEIVER",
        "https://www.superdunga.com.br/modulos/tesouraria/receber_auxiliar.php",
    )
    if not receiver.startswith("https://"):
        raise RuntimeError("O receptor deve usar HTTPS")
    session = requests.Session()
    session.headers.update({"X-Sync-Token": token})
    retry = Retry(
        total=3, backoff_factor=2, status_forcelist=[429, 500, 502, 503, 504],
        allowed_methods=["GET", "POST"],
    )
    session.mount("https://", HTTPAdapter(max_retries=retry))
    session.mount("http://", HTTPAdapter(max_retries=retry))
    local_client = app.test_client()

    def local_get(path, **params):
        response = local_client.get(path, query_string=params)
        if response.status_code != 200:
            raise RuntimeError(f"Falha na leitura local de {path}: HTTP {response.status_code}: {response.get_json()}")
        return response.get_json()

    description = local_get(f"/schema/{table}")
    schema = description["fields"]
    key_column = TABLES[table][1]
    key_columns = [key_column] if key_column is not None else description["keys"]
    if not {"EMPRESA", *key_columns}.issubset({field["name"] for field in schema}):
        raise RuntimeError(f"{table} sem EMPRESA ou chave primaria")

    for firebird_company, company in mappings:
        source_count = int(local_get(f"/contagem/{table}", empresa=firebird_company)["count"])
        if source_count == 0:
            raise RuntimeError(f"{table} vazia na empresa {firebird_company}; snapshot cancelado")
        sync_id = str(uuid.uuid4())
        common = {
            "source": source, "firebird_company": firebird_company,
            "company": company, "table": table, "sync_id": sync_id,
        }
        if key_column is None:
            common["keys"] = key_columns

        def send(action, **extra):
            response = session.post(receiver, json={**common, "action": action, **extra}, timeout=180)
            response.raise_for_status()
            body = response.json()
            if body.get("status") != "ok":
                raise RuntimeError(body.get("erro", "Resposta inesperada do receptor"))
            return body

        send("ping")
        send("start", schema=schema)
        after = None if key_column is None else 0
        total = 0
        while True:
            page = {"empresa": firebird_company, "limite": page_size}
            if key_column is not None:
                page["apos"] = after
            elif after is not None:
                page["cursor"] = ",".join(map(str, after))
            rows = local_get(f"/dados/{table}", **page)["rows"]
            if not rows:
                break
            keys = [int(row[key_column]) if key_column is not None else tuple(int(row[column]) for column in key_columns) for row in rows]
            if keys != sorted(set(keys)) or (after is not None and keys[0] <= after):
                raise RuntimeError(f"Paginacao de {table} nao esta estritamente crescente")
            send("batch", rows=rows)
            after = keys[-1]
            total += len(rows)
            print(f"{table}: Firebird {firebird_company} -> SuperDunga {company}: {total}", flush=True)
        if total != source_count:
            raise RuntimeError(f"Snapshot incompleto: Firebird={source_count}, enviados={total}")
        final_source_count = int(local_get(f"/contagem/{table}", empresa=firebird_company)["count"])
        if final_source_count != source_count:
            raise RuntimeError(
                f"{table} mudou durante a leitura: inicio={source_count}, fim={final_source_count}"
            )
        result = send("finish", expected=total)
        print(f"{table} finalizada: {result['received']} registros, {result['marked_absent']} ausentes", flush=True)


def sync_incremental(table, selected_company, page_size):
    if TABLES[table][1] is None:
        raise RuntimeError("Incremental das novas tabelas ainda nao habilitada")
    import requests
    from requests.adapters import HTTPAdapter
    from urllib3.util.retry import Retry

    source = os.environ.get("AUXILIAR_SOURCE", "").lower()
    mappings = [pair for pair in MAPPINGS.get(source, []) if selected_company in (None, pair[0])]
    if not mappings:
        raise RuntimeError("Empresa nao mapeada para este servidor auxiliar")
    token = os.environ.get("AUXILIAR_SYNC_TOKEN")
    if not token:
        raise RuntimeError("AUXILIAR_SYNC_TOKEN nao configurado")
    receiver = os.environ.get(
        "AUXILIAR_RECEIVER",
        "https://www.superdunga.com.br/modulos/tesouraria/receber_auxiliar.php",
    )
    if not receiver.startswith("https://"):
        raise RuntimeError("O receptor deve usar HTTPS")
    session = requests.Session()
    session.headers.update({"X-Sync-Token": token})
    session.mount("https://", HTTPAdapter(max_retries=Retry(
        total=3, backoff_factor=2, status_forcelist=[429, 500, 502, 503, 504],
        allowed_methods=["POST"],
    )))
    state_dir = Path(os.environ.get("APPDATA", ".")) / "SuperDungaAuxiliar" / "state"
    state_dir.mkdir(parents=True, exist_ok=True)
    source_table, key_column = TABLES[table]

    for firebird_company, company in mappings:
        state_file = state_dir / f"{source}-{table}-{firebird_company}.json"
        connection = firebird_connection()
        try:
            cursor = connection.cursor()
            cursor.execute("SELECT CURRENT_TIMESTAMP FROM RDB$DATABASE")
            cutoff = cursor.fetchone()[0] - timedelta(minutes=2)
            if state_file.exists():
                state = json.loads(state_file.read_text(encoding="utf-8"))
                since = datetime.fromisoformat(state["cutoff"]) - timedelta(minutes=10)
            else:
                since = cutoff - timedelta(days=1)
            if cutoff <= since:
                raise RuntimeError("Janela incremental invalida; verifique o relogio do Firebird")

            common = {
                "source": source, "firebird_company": firebird_company,
                "company": company, "table": table, "sync_id": str(uuid.uuid4()),
            }

            def send(action, **extra):
                response = session.post(receiver, json={**common, "action": action, **extra}, timeout=180)
                response.raise_for_status()
                body = response.json()
                if body.get("status") != "ok":
                    raise RuntimeError(body.get("erro", "Resposta inesperada do receptor"))
                return body

            send("ping")
            cursor.execute(
                f"SELECT * FROM {source_table} WHERE EMPRESA = ? "
                "AND REGSTAMP >= ? AND REGSTAMP < ? "
                f"ORDER BY REGSTAMP, {key_column}",
                (firebird_company, since, cutoff),
            )
            columns = [column[0] for column in cursor.description]
            total = 0
            while True:
                batch = cursor.fetchmany(page_size)
                if not batch:
                    break
                rows = [dict(zip(columns, map(convert, row))) for row in batch]
                send("delta_batch", rows=rows)
                total += len(rows)
            temporary = state_file.with_suffix(".tmp")
            temporary.write_text(json.dumps({"cutoff": cutoff.isoformat()}), encoding="utf-8")
            os.replace(temporary, state_file)
            print(
                f"{table} incremental: Firebird {firebird_company} -> SuperDunga {company}: "
                f"{total} registros; ate {cutoff.isoformat(sep=' ')}", flush=True,
            )
        finally:
            connection.close()


if __name__ == "__main__":
    if not allowed_companies():
        raise SystemExit("Defina AUXILIAR_SOURCE=armazem ou emporio")
    parser = argparse.ArgumentParser()
    parser.add_argument("--inspect-est026", action="store_true")
    parser.add_argument("--inspect-table", choices=TABLES)
    parser.add_argument("--sync-table", choices=TABLES)
    parser.add_argument("--incremental-table", choices=TABLES)
    parser.add_argument("--company", type=int)
    parser.add_argument("--page-size", type=int, default=100)
    args = parser.parse_args()
    if not 1 <= args.page_size <= 1000:
        parser.error("--page-size deve estar entre 1 e 1000")
    if sum(map(bool, (args.inspect_est026, args.inspect_table, args.sync_table, args.incremental_table))) > 1:
        parser.error("Escolha apenas uma operacao")
    if args.inspect_est026:
        inspect_est026()
    elif args.inspect_table:
        response = app.test_client().get(f"/schema/{args.inspect_table}")
        if response.status_code != 200:
            raise SystemExit(f"Falha ao consultar esquema: HTTP {response.status_code}")
        print(json.dumps(response.get_json(), indent=2))
    elif args.sync_table:
        sync_auxiliary(args.sync_table, args.company, args.page_size)
    elif args.incremental_table:
        sync_incremental(args.incremental_table, args.company, args.page_size)
    elif not sys.argv[1:]:
        app.run(host="127.0.0.1", port=int(os.environ.get("AUXILIAR_API_PORT", "5001")))
    else:
        parser.error("Informe --inspect-est026, --inspect-table, --sync-table ou --incremental-table")
