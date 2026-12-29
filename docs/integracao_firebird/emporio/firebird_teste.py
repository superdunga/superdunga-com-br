# -*- coding: utf-8 -*-

print("ARQUIVO CORRETO CARREGADO")

from flask import Flask, jsonify, request
import fdb

app = Flask(__name__)


def conectar():
    host = 'localhost'
    banco = r'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB'
    usuario = 'SYSDBA'
    senha = 'masterkey'

    return fdb.connect(
        dsn=f"{host}:{banco}",
        user=usuario,
        password=senha,
        charset='UTF8'
    )


def tratar_valor(valor):
    if hasattr(valor, 'strftime'):
        return valor.strftime('%Y-%m-%d %H:%M:%S')

    elif str(type(valor)).find("Decimal") != -1:
        return float(valor)

    elif isinstance(valor, bytes):
        try:
            return valor.decode('utf-8', errors='ignore')
        except:
            return str(valor)

    return valor


def empresa_requisitada():
    return request.args.get("empresa", default=None, type=int)


def buscar_ativos(tabela, colunas, order_by=None, limit=None, offset=0, empresa=None):
    con = conectar()
    cursor = con.cursor()

    colunas_sql = ", ".join(colunas)
    order_sql = order_by or colunas_sql
    rows_sql = ""

    if limit is not None:
        limit = max(1, int(limit))
        offset = max(0, int(offset))
        inicio = offset + 1
        fim = offset + limit
        rows_sql = f" ROWS {inicio} TO {fim}"

    filtro_empresa = " WHERE EMPRESA = ?" if empresa is not None else ""
    parametros = (int(empresa),) if empresa is not None else ()

    cursor.execute(f"""
        SELECT {colunas_sql}
        FROM {tabela}
        {filtro_empresa}
        ORDER BY {order_sql}
        {rows_sql}
    """, parametros)

    dados = []
    for row in cursor.fetchall():
        if len(colunas) == 1:
            dados.append(tratar_valor(row[0]))
        else:
            registro = {}
            for i, coluna in enumerate(colunas):
                registro[coluna] = tratar_valor(row[i])
            dados.append(registro)

    con.close()
    return dados


def buscar_por_regstamp(tabela, ultima_regstamp, order_by="REGSTAMP", empresa=None):
    con = conectar()
    cursor = con.cursor()

    filtro_empresa = ""
    parametros = [ultima_regstamp]
    if empresa is not None:
        filtro_empresa = " AND EMPRESA = ?"
        parametros.append(int(empresa))

    cursor.execute(f"""
        SELECT *
        FROM {tabela}
        WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
        {filtro_empresa}
        ORDER BY {order_by}
    """, tuple(parametros))

    colunas = [desc[0] for desc in cursor.description]
    dados = []

    for row in cursor.fetchall():
        registro = {}
        for i, valor in enumerate(row):
            registro[colunas[i]] = tratar_valor(valor)
        dados.append(registro)

    con.close()
    return dados


@app.route("/dados/bnc001", methods=["GET"])
def dados_bnc001():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM BNC001
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
              {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, MOVCONTADOR
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route('/dados/bnc001_ids', methods=['GET'])
def bnc001_ids():
    try:
        con = conectar()
        cursor = con.cursor()

        empresa = empresa_requisitada()
        if empresa is None:
            cursor.execute("SELECT MOVCONTADOR FROM BNC001")
        else:
            cursor.execute("SELECT MOVCONTADOR FROM BNC001 WHERE EMPRESA = ?", (empresa,))
        dados = [row[0] for row in cursor.fetchall()]

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({'erro': str(e)}), 500


@app.route("/dados/bnc005_ativos", methods=["GET"])
def dados_bnc005_ativos():
    try:
        return jsonify(buscar_ativos("BNC005", ["ESCONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/bnc002_ativos", methods=["GET"])
def dados_bnc002_ativos():
    try:
        return jsonify(buscar_ativos("BNC002", ["CBCONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/bnc005", methods=["GET"])
def dados_bnc005():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM BNC005
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, ESCONTADOR
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/bnc002", methods=["GET"])
def dados_bnc002():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM BNC002
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, CBCONTADOR
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cp001_ativos", methods=["GET"])
def dados_cp001_ativos():
    try:
        return jsonify(buscar_ativos("CP001", ["CPCONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cp003_ativos", methods=["GET"])
def dados_cp003_ativos():
    try:
        return jsonify(buscar_ativos("CP003", ["FCONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cp004_ativos", methods=["GET"])
def dados_cp004_ativos():
    try:
        return jsonify(buscar_ativos("CP004", ["QTCPCONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cr002_ativos", methods=["GET"])
def dados_cr002_ativos():
    try:
        return jsonify(buscar_ativos("CR002", ["CLICONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/rep001", methods=["GET"])
def dados_rep001():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = request.args.get("empresa", default=None, type=int)
        return jsonify(buscar_por_regstamp("REP001", ultima_regstamp, "REGSTAMP, EMPRESA", empresa))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/func001", methods=["GET"])
def dados_func001():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = request.args.get("empresa", default=None, type=int)
        return jsonify(buscar_por_regstamp("FUNC001", ultima_regstamp, "REGSTAMP, EMPRESA", empresa))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cp001", methods=["GET"])
def dados_cp001():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM CP001
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, CPCONTADOR
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cp003", methods=["GET"])
def dados_cp003():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM CP003
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, FCONTADOR
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cp004", methods=["GET"])
def dados_cp004():
    try:
        empresa = empresa_requisitada()
        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " WHERE EMPRESA = ?" if empresa is not None else ""
        parametros = (empresa,) if empresa is not None else ()
        sql = f"""
            SELECT *
            FROM CP004
            {filtro_empresa}
            ORDER BY EMPRESA, QTCPCONTADOR
        """

        cursor.execute(sql, parametros)

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est004_ativos", methods=["GET"])
def dados_est004_ativos():
    try:
        return jsonify(buscar_ativos("EST004", ["CODPRODUTO"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est005_ativos", methods=["GET"])
def dados_est005_ativos():
    try:
        return jsonify(buscar_ativos("EST005", ["COMPRACONTADOR"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est006_ativos", methods=["GET"])
def dados_est006_ativos():
    try:
        return jsonify(buscar_ativos("EST006", ["ITEMCOMPRACONTADOR", "COMPRACONTA"], empresa=empresa_requisitada()))
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/zconfig005_ativos", methods=["GET"])
def dados_zconfig005_ativos():
    try:
        con = conectar()
        cursor = con.cursor()

        empresa = empresa_requisitada()
        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = (empresa,) if empresa is not None else ()
        cursor.execute(f"""
            SELECT CODUSER
            FROM ZCONFIG005
            WHERE DESATIVADO = '0'
            {filtro_empresa}
            ORDER BY CODUSER
        """, parametros)

        dados = [row[0] for row in cursor.fetchall()]

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est005", methods=["GET"])
def dados_est005():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM EST005
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, COMPRACONTADOR
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est006", methods=["GET"])
def dados_est006():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM EST006
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, COMPRACONTA
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est008_ativos", methods=["GET"])
def dados_est008_ativos():
    try:
        limit = request.args.get("limit", default=1000, type=int)
        offset = request.args.get("offset", default=0, type=int)
        item_inicio = request.args.get("item_inicio", default=55908, type=int)
        empresa = empresa_requisitada()

        limit = max(1, int(limit))
        offset = max(0, int(offset))
        inicio = offset + 1
        fim = offset + limit

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [item_inicio]
        if empresa is not None:
            parametros.append(empresa)
        cursor.execute(f"""
            SELECT EMPRESA, ITEMVENDACONTADOR, VENDACONTA, PRODUTO
            FROM EST008
            WHERE ITEMVENDACONTADOR >= ?
            {filtro_empresa}
            ORDER BY EMPRESA, ITEMVENDACONTADOR, VENDACONTA, PRODUTO
            ROWS {inicio} TO {fim}
        """, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est007_ativos", methods=["GET"])
def dados_est007_ativos():
    try:
        inicio = request.args.get("inicio", type=str)
        fim = request.args.get("fim", type=str)
        empresa = empresa_requisitada()

        if not inicio or not fim:
            return jsonify({"erro": "Informe inicio e fim"}), 400

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [inicio, fim]
        if empresa is not None:
            parametros.append(empresa)
        cursor.execute(f"""
            SELECT VENDACONTADOR
            FROM EST007
            WHERE DTEMISSAO BETWEEN ? AND ?
            {filtro_empresa}
            ORDER BY VENDACONTADOR
        """, tuple(parametros))

        dados = [row[0] for row in cursor.fetchall()]

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est004", methods=["GET"])
def dados_est004():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM EST004
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, CODPRODUTO
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/estoque_calculado", methods=["GET"])
def dados_estoque_calculado():
    try:
        empresa = request.args.get("empresa", type=int)
        limit = max(1, min(500, request.args.get("limit", default=100, type=int)))
        offset = max(0, request.args.get("offset", default=0, type=int))

        if empresa is None:
            return jsonify({"erro": "Informe a empresa"}), 400

        inicio = offset + 1
        fim = offset + limit
        con = conectar()
        cursor = con.cursor()
        cursor.execute(f"""
            SELECT
                E.EMPRESA,
                E.CODPRODUTO,
                COALESCE((
                    SELECT L.ZTOTALESTOQUE
                    FROM SP_CALCESTOQUE_LOJA(
                        E.EMPRESA, '31.12.3333', '01.01.1000', E.CODPRODUTO
                    ) L
                ), 0) AS ESTOQUE_GERAL,
                COALESCE((
                    SELECT R.ZTOTALESTOQUE
                    FROM SP_CALCESTOQUE_RESERVA(
                        E.EMPRESA, '01.01.3333', E.CODPRODUTO
                    ) R
                ), 0) AS ESTOQUE_RESERVADO
            FROM EST004 E
            WHERE E.EMPRESA = ?
            ORDER BY E.CODPRODUTO
            ROWS {inicio} TO {fim}
        """, (empresa,))

        colunas = [desc[0] for desc in cursor.description]
        dados = []
        for row in cursor.fetchall():
            registro = {colunas[i]: tratar_valor(valor) for i, valor in enumerate(row)}
            geral = float(registro.get("ESTOQUE_GERAL") or 0)
            reservado = float(registro.get("ESTOQUE_RESERVADO") or 0)
            registro["ESTOQUE_DISPONIVEL"] = geral - reservado
            dados.append(registro)

        con.close()
        return jsonify(dados)
    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est008", methods=["GET"])
def dados_est008():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        limit = request.args.get("limit", default=1000, type=int)
        offset = request.args.get("offset", default=0, type=int)
        item_inicio = request.args.get("item_inicio", default=55908, type=int)
        empresa = empresa_requisitada()

        limit = max(1, int(limit))
        offset = max(0, int(offset))
        inicio = offset + 1
        fim = offset + limit

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp, int(item_inicio)]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM EST008
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
              AND ITEMVENDACONTADOR >= ?
              {filtro_empresa}
            ORDER BY REGSTAMP, EMPRESA, VENDACONTA, ITEMVENDACONTADOR
            ROWS {inicio} TO {fim}
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cr001", methods=["GET"])
def dados_cr001():
    from datetime import datetime
    from decimal import Decimal

    empresa = request.args.get("empresa", default=1, type=int)
    if empresa not in (1, 6):
        return jsonify({"erro": "Empresa invalida"}), 400
    marca = request.args.get("ultima_regstamp", "1900-01-01 00:00:00")
    sql = "SELECT * FROM CR001 WHERE EMPRESA = ?"
    params = [empresa]
    if marca != "1900-01-01 00:00:00":
        # Rele empates e permite retomar um envio interrompido entre lotes.
        sql += " AND REGSTAMP >= ?"
        params.append(datetime.fromisoformat(marca))
    sql += " ORDER BY REGSTAMP, CRCONTADOR"
    con = conectar()
    try:
        cursor = con.cursor()
        cursor.execute(sql, tuple(params))
        campos = [col[0].strip() for col in cursor.description]
        return jsonify([{
            campo: (format(valor, "f") if isinstance(valor, Decimal) else
                    valor.strftime("%Y-%m-%d %H:%M:%S.%f") if isinstance(valor, datetime) else
                    tratar_valor(valor))
            for campo, valor in zip(campos, row)
        } for row in cursor])
    finally:
        con.close()


@app.route("/dados/cr001_ativos", methods=["GET"])
def dados_cr001_ativos():
    try:
        inicio = request.args.get("inicio", type=str)
        fim = request.args.get("fim", type=str)
        empresa = empresa_requisitada()

        if not inicio or not fim:
            return jsonify({"erro": "Informe inicio e fim"}), 400

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        sql = f"""
            SELECT CRCONTADOR
            FROM CR001
            WHERE DTLANC BETWEEN ? AND ?
            {filtro_empresa}
            ORDER BY CRCONTADOR
        """

        parametros = [inicio, fim]
        if empresa is not None:
            parametros.append(empresa)
        cursor.execute(sql, tuple(parametros))
        dados = [row[0] for row in cursor.fetchall()]

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/cr003", methods=["GET"])
@app.route("/dados/cr003_ativos", methods=["GET"])
def dados_cr003():
    from datetime import datetime
    from decimal import Decimal

    empresa = empresa_requisitada()
    if empresa not in (1, 6):
        return jsonify({"erro": "Empresa invalida"}), 400

    ativos = request.path.endswith("_ativos")
    params = [empresa]
    campos = "QTCRCONTADOR" if ativos else "*"
    sql = f"SELECT {campos} FROM CR003 WHERE EMPRESA = ?"
    if ativos:
        inicio, fim = request.args.get("inicio"), request.args.get("fim")
        if not inicio or not fim:
            return jsonify({"erro": "Informe inicio e fim"}), 400
        sql += " AND DTREC BETWEEN ? AND ? ORDER BY QTCRCONTADOR"
        params.extend([inicio, fim])
    else:
        marca = request.args.get("ultima_regstamp", "1900-01-01 00:00:00")
        if marca != "1900-01-01 00:00:00":
            # Rele o empate se um lote anterior terminou no meio do mesmo REGSTAMP.
            sql += " AND REGSTAMP >= ?"
            params.append(datetime.fromisoformat(marca))
        sql += " ORDER BY REGSTAMP, QTCRCONTADOR"

    con = conectar()
    try:
        cursor = con.cursor()
        cursor.execute(sql, tuple(params))
        if ativos:
            return jsonify([row[0] for row in cursor])
        colunas = [desc[0].strip() for desc in cursor.description]
        return jsonify([{
            campo: (format(valor, "f") if isinstance(valor, Decimal) else
                    valor.strftime("%Y-%m-%d %H:%M:%S.%f") if isinstance(valor, datetime) else
                    tratar_valor(valor))
            for campo, valor in zip(colunas, row)
        } for row in cursor])
    finally:
        con.close()


@app.route("/dados/cr002", methods=["GET"])
def dados_cr002():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM CR002
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
            {filtro_empresa}
            ORDER BY REGSTAMP
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/zconfig005", methods=["GET"])
def dados_zconfig005():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT EMPRESA, CODUSER, NOMEUSER, DESATIVADO, CODCX, REGSTAMP
            FROM ZCONFIG005
            WHERE DESATIVADO = '0'
              AND REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
              {filtro_empresa}
            ORDER BY REGSTAMP
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route("/dados/est007", methods=["GET"])
def dados_est007():
    try:
        ultima_regstamp = request.args.get("ultima_regstamp", default="1900-01-01 00:00:00", type=str)
        empresa = empresa_requisitada()

        con = conectar()
        cursor = con.cursor()

        filtro_empresa = " AND EMPRESA = ?" if empresa is not None else ""
        parametros = [ultima_regstamp]
        if empresa is not None:
            parametros.append(empresa)
        sql = f"""
            SELECT *
            FROM EST007
            WHERE REGSTAMP >= DATEADD(1 SECOND TO CAST(? AS TIMESTAMP))
              {filtro_empresa}
            ORDER BY REGSTAMP
        """

        cursor.execute(sql, tuple(parametros))

        colunas = [desc[0] for desc in cursor.description]
        dados = []

        for row in cursor.fetchall():
            registro = {}
            for i, valor in enumerate(row):
                registro[colunas[i]] = tratar_valor(valor)
            dados.append(registro)

        con.close()
        return jsonify(dados)

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


@app.route('/update/cr001', methods=['POST'])
def update_cr001():
    try:
        dados = request.get_json()

        if not dados:
            return jsonify({"erro": "JSON vazio"}), 400

        if isinstance(dados, list):

            con = conectar()
            cursor = con.cursor()

            atualizados = 0
            resultados = []

            for item in dados:

                crcontador = item.get("CRCONTADOR")
                empresa = item.get("FIREBIRD_EMPRESA")
                chave = item.get("CHAVEINTEGRACAO")
                cm = item.get("CMCONTADOR")
                dtvenc = item.get("DTVENC")
                operacao = str(item.get("OPERACAO") or "").upper()
                fila_id = item.get("FILA_ID")

                if not crcontador or empresa is None:
                    resultados.append({
                        "CRCONTADOR": crcontador,
                        "status": "ERRO",
                        "erro": "CRCONTADOR ou FIREBIRD_EMPRESA nao informado"
                    })
                    continue

                cursor.execute("""
                    SELECT CHAVEINTEGRACAO, CMCONTADOR, DTVENC
                    FROM CR001
                    WHERE CRCONTADOR = ? AND EMPRESA = ?
                """, (crcontador, int(empresa)))
                atual = cursor.fetchone()

                if not atual:
                    if operacao == "DESVINCULAR":
                        resultados.append({
                            "FILA_ID": fila_id,
                            "status": "OBSOLETO",
                            "erro": "CR001 nao encontrado no Firebird"
                        })
                    else:
                        resultados.append({
                            "CRCONTADOR": crcontador,
                            "status": "ERRO",
                            "erro": "CR001 nao encontrado no Firebird"
                        })
                    continue

                chave_atual, cm_atual, _ = atual

                if operacao == "DESVINCULAR":
                    esperado = item.get("CHAVEINTEGRACAO_ANTERIOR")
                    if chave_atual is None:
                        resultados.append({"FILA_ID": fila_id, "status": "SINCRONIZADO"})
                    elif str(chave_atual) == str(esperado):
                        cursor.execute("""
                            UPDATE CR001 SET CHAVEINTEGRACAO = NULL
                            WHERE CRCONTADOR = ? AND EMPRESA = ? AND CHAVEINTEGRACAO = ?
                        """, (crcontador, int(empresa), chave_atual))
                        atualizados += cursor.rowcount
                        resultados.append({"FILA_ID": fila_id, "status": "SINCRONIZADO"})
                    else:
                        resultados.append({
                            "FILA_ID": fila_id,
                            "status": "OBSOLETO",
                            "erro": "CHAVEINTEGRACAO foi alterada apos o desvinculo"
                        })
                    continue

                if chave is not None and chave_atual is not None and str(chave_atual) != str(chave):
                    resultados.append({
                        "CRCONTADOR": crcontador,
                        "status": "ERRO",
                        "erro": "CHAVEINTEGRACAO pertence a outro recebivel"
                    })
                    continue

                campos = []
                valores = []

                if chave is not None and chave_atual is None:
                    campos.append("CHAVEINTEGRACAO = ?")
                    valores.append(chave)

                if cm is not None:
                    campos.append("CMCONTADOR = ?")
                    valores.append(cm)

                if dtvenc not in (None, ""):
                    campos.append("DTVENC = ?")
                    valores.append(dtvenc)

                if campos:
                    valores.extend([crcontador, int(empresa)])
                    sql = f"UPDATE CR001 SET {', '.join(campos)} WHERE CRCONTADOR = ? AND EMPRESA = ?"
                    cursor.execute(sql, tuple(valores))

                cursor.execute("""
                    SELECT CHAVEINTEGRACAO, CMCONTADOR, DTVENC
                    FROM CR001
                    WHERE CRCONTADOR = ? AND EMPRESA = ?
                """, (crcontador, int(empresa)))
                confirmado = cursor.fetchone()
                chave_confirmada, cm_confirmado, dtvenc_confirmado = confirmado

                divergencias = []
                if chave is not None and str(chave_confirmada) != str(chave):
                    divergencias.append("CHAVEINTEGRACAO")
                if cm is not None and int(cm_confirmado or 0) != int(cm):
                    divergencias.append("CMCONTADOR")
                if dtvenc not in (None, "") and str(dtvenc_confirmado)[:10] != str(dtvenc)[:10]:
                    divergencias.append("DTVENC")

                if divergencias:
                    resultados.append({
                        "CRCONTADOR": crcontador,
                        "status": "ERRO",
                        "erro": "Campos nao confirmados: " + ", ".join(divergencias)
                    })
                else:
                    atualizados += 1
                    resultados.append({
                        "CRCONTADOR": crcontador,
                        "status": "SINCRONIZADO"
                    })

            con.commit()
            con.close()

            return jsonify({
                "status": "ok",
                "atualizados": atualizados,
                "resultados": resultados
            })

        crcontador = dados.get("CRCONTADOR")
        campo = dados.get("campo")
        valor = dados.get("valor")

        if not crcontador or not campo:
            return jsonify({"erro": "Dados incompletos"}), 400

        campos_permitidos = ["CMCONTADOR", "DTVENC"]

        if campo not in campos_permitidos:
            return jsonify({"erro": "Campo nao permitido"}), 403

        con = conectar()
        cursor = con.cursor()

        cursor.execute(f"SELECT {campo} FROM CR001 WHERE CRCONTADOR = ?", (crcontador,))
        antigo = cursor.fetchone()

        if not antigo:
            return jsonify({"erro": "Registro nao encontrado"}), 404

        sql = f"UPDATE CR001 SET {campo} = ? WHERE CRCONTADOR = ?"
        cursor.execute(sql, (valor, crcontador))

        con.commit()
        con.close()

        return jsonify({
            "status": "ok",
            "modo": "manual"
        })

    except Exception as e:
        return jsonify({"erro": str(e)}), 500


if __name__ == "__main__":
    from waitress import serve
    print("Iniciando servidor producao waitress...")
    serve(app, host="0.0.0.0", port=5000)
