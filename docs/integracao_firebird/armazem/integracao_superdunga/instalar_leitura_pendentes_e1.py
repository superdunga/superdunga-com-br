"""Install the principal E1 pending-catalog views with the executor stopped."""
import io
import json
import ntpath
import os
import shutil
import sys
from contextlib import closing, redirect_stdout
from pathlib import Path
from uuid import uuid4

if os.environ.get("COMPUTERNAME", "").upper() != "SRVARM":
    raise SystemExit("Somente SRVARM.")
src = Path(__file__).resolve().parent
dst = Path(os.environ["ProgramFiles"]) / "SuperDungaIVBCadastrosE1Principal"
sys.path.insert(0, str(dst))
from coletar_carga_ivb import colunas_origem

mapa = json.loads((Path.home() / "Downloads/ivb_mapa_campos.json").read_text(encoding="utf-8-sig"))
specs = {s["tabela"]: s for s in mapa["cadastros"]}
tabelas = "EST002 EST003 EST004 EST017 EST021 EST038 EST018 CR002 REP003 REP004 CP003 EST001 CR004 CP002".split()
sys.path.extend([r"C:\xampp\htdocs", r"C:\integracao_superdunga"])
with redirect_stdout(io.StringIO()):
    from firebird_teste import conectar
    con = conectar()
arquivos = ["plano_cadastros_manual_ivb.py", "agente_cadastros_periodico.py"]
backup = dst / ("backup-leitura-" + uuid4().hex)
with closing(con):
    cur = con.cursor()
    cur.execute("SELECT CURRENT_USER,MON$DATABASE_NAME FROM MON$DATABASE")
    usr, db = cur.fetchone()
    if usr.strip() != "SYSDBA" or ntpath.normcase(db.strip()) != ntpath.normcase(r"C:\Adm_EmporioDunga\Data\ESTOQUE.FDB"):
        raise SystemExit("Banco ou usuario inesperado.")
    backup.mkdir()
    for nome in arquivos:
        compile((src / nome).read_bytes(), nome, "exec")
        shutil.copy2(dst / nome, backup / nome)
    try:
        for tabela in tabelas:
            spec = specs[tabela]
            campos = colunas_origem(spec, *spec["chave"], "REGIMPORT", "REGSTAMP")
            view = "SD_IVB_L_E1_" + tabela
            cur.execute(f"CREATE VIEW {view} AS SELECT {', '.join(campos)} FROM {tabela} WHERE EMPRESA=1 AND REGIMPORT='N'")
            cur.execute(f"GRANT SELECT ON {view} TO USER SD_IVB_ORIGEM_RO")
        for nome in arquivos:
            shutil.copy2(src / nome, dst / nome)
        con.commit()
    except BaseException:
        con.rollback()
        for nome in arquivos:
            shutil.copy2(backup / nome, dst / nome)
        raise
print("OK: 14 views de pendentes criadas; executor atualizado. Backup:", backup)
