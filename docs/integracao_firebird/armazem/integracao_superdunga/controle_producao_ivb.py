"""Durable manual-lot control for Armazem company 1; no Firebird operations."""

from contextlib import closing, contextmanager
from datetime import datetime, timezone
import json
import re
import sqlite3
from uuid import uuid4


FASES = ('cadastros', 'compras_cte', 'estoque_auxiliar', 'vendas_aptas')
FASES_COM_GRAVACAO = frozenset(FASES) - {'estoque_auxiliar'}
SHA256 = re.compile(r'[0-9a-f]{64}')


class LoteBloqueado(RuntimeError):
    pass


def agora():
    return datetime.now(timezone.utc).isoformat()


def serializar(valor):
    return json.dumps(valor, allow_nan=False, sort_keys=True, separators=(',', ':'))


class ControleProducao:
    def __init__(self, arquivo):
        self.arquivo = arquivo
        with self._transacao() as con:
            con.execute("""CREATE TABLE IF NOT EXISTS lotes (
                id TEXT PRIMARY KEY,
                previa TEXT NOT NULL UNIQUE,
                identidades TEXT NOT NULL,
                aprovado_por TEXT NOT NULL,
                criado_em TEXT NOT NULL,
                fase INTEGER NOT NULL DEFAULT 0,
                situacao TEXT NOT NULL CHECK (
                    situacao IN ('pronto', 'em_execucao', 'concluido', 'conferencia_manual')),
                tentativa TEXT
            )""")
            con.execute("""CREATE UNIQUE INDEX IF NOT EXISTS um_lote_aberto
                ON lotes ((1)) WHERE situacao <> 'concluido'""")
            con.execute("""CREATE TABLE IF NOT EXISTS comprovantes (
                lote TEXT NOT NULL REFERENCES lotes(id),
                fase INTEGER NOT NULL,
                resultado TEXT NOT NULL,
                registrado_em TEXT NOT NULL,
                PRIMARY KEY (lote, fase)
            )""")
            con.execute("""CREATE TABLE IF NOT EXISTS confirmacoes_auxiliar (
                lote TEXT NOT NULL REFERENCES lotes(id),
                fase INTEGER NOT NULL,
                tentativa TEXT NOT NULL,
                operacoes TEXT NOT NULL,
                registrado_em TEXT NOT NULL,
                PRIMARY KEY (lote, fase)
            )""")

    @contextmanager
    def _transacao(self):
        with closing(sqlite3.connect(self.arquivo, isolation_level=None, timeout=5)) as con:
            con.row_factory = sqlite3.Row
            con.execute('PRAGMA synchronous = FULL')
            con.execute('PRAGMA foreign_keys = ON')
            con.execute('BEGIN IMMEDIATE')
            try:
                yield con
            except BaseException:
                con.rollback()
                raise
            else:
                con.commit()

    def aprovar(self, *, empresa, automatico, previa, identidades, aprovado_por):
        if type(empresa) is not int or empresa != 1 or automatico is not False:
            raise ValueError('Somente lote manual da empresa 1.')
        if not isinstance(previa, str) or not SHA256.fullmatch(previa):
            raise ValueError('Informe a assinatura da previa aprovada.')
        if (set(identidades) != {'principal', 'auxiliar'}
                or any(not isinstance(v, str) or not SHA256.fullmatch(v) for v in identidades.values())
                or identidades['principal'] == identidades['auxiliar']):
            raise ValueError('Identidades dos dois bancos invalidas.')
        if not isinstance(aprovado_por, str) or not aprovado_por.strip():
            raise ValueError('Informe o operador responsavel.')
        lote = uuid4().hex
        with self._transacao() as con:
            try:
                con.execute("""INSERT INTO lotes (id, previa, identidades, aprovado_por, criado_em, situacao)
                    VALUES (?, ?, ?, ?, ?, 'pronto')""",
                            (lote, previa, serializar(identidades), aprovado_por.strip(), agora()))
            except sqlite3.IntegrityError as erro:
                raise LoteBloqueado('Ja existe lote em aberto ou esta previa ja foi utilizada.') from erro
        return lote

    def iniciar(self, lote, fase, *, identidades):
        """Persist the write intent before handing work to either connector."""
        tentativa = uuid4().hex
        with self._transacao() as con:
            atual = self._lote(con, lote)
            if (atual['situacao'] != 'pronto' or atual['fase'] >= len(FASES)
                    or FASES[atual['fase']] != fase):
                raise LoteBloqueado('Fase fora de ordem ou execucao anterior ainda sem confirmacao.')
            if serializar(identidades) != atual['identidades']:
                raise LoteBloqueado('As identidades nao correspondem a previa aprovada.')
            con.execute("UPDATE lotes SET situacao = 'em_execucao', tentativa = ? WHERE id = ?",
                        (tentativa, lote))
        return tentativa

    def registrar_auxiliar(self, lote, tentativa, *, operacoes):
        if not isinstance(operacoes, list):
            raise ValueError('Informe as operacoes confirmadas pelo auxiliar.')
        with self._transacao() as con:
            atual = self._tentativa(con, lote, tentativa)
            if FASES[atual['fase']] not in FASES_COM_GRAVACAO:
                raise LoteBloqueado('Esta fase nao grava no auxiliar.')
            try:
                con.execute('INSERT INTO confirmacoes_auxiliar VALUES (?, ?, ?, ?, ?)',
                            (lote, atual['fase'], tentativa, serializar(operacoes), agora()))
            except sqlite3.IntegrityError as erro:
                raise LoteBloqueado('O auxiliar ja confirmou esta fase.') from erro

    def concluir(self, lote, tentativa, *, resultado):
        """An uncertain outcome must never advance the lot or allow automatic replay."""
        if (not isinstance(resultado, dict)
                or resultado.get('situacao') not in ('confirmado', 'inconclusivo')
                or not isinstance(resultado.get('integrados'), list)
                or not isinstance(resultado.get('pendentes'), list)):
            raise ValueError('Comprovante da fase incompleto.')
        with self._transacao() as con:
            atual = self._tentativa(con, lote, tentativa)
            if resultado['situacao'] == 'confirmado' and FASES[atual['fase']] in FASES_COM_GRAVACAO:
                registrado = con.execute("""SELECT operacoes FROM confirmacoes_auxiliar
                    WHERE lote = ? AND fase = ? AND tentativa = ?""", (lote, atual['fase'], tentativa)).fetchone()
                if registrado is None or registrado['operacoes'] != serializar(resultado['integrados']):
                    raise LoteBloqueado('O resultado nao confere com o comprovante do auxiliar.')
            con.execute('INSERT INTO comprovantes VALUES (?, ?, ?, ?)',
                        (lote, atual['fase'], serializar(resultado), agora()))
            if resultado['situacao'] == 'inconclusivo':
                con.execute("UPDATE lotes SET situacao = 'conferencia_manual' WHERE id = ?", (lote,))
            else:
                proxima = atual['fase'] + 1
                situacao = 'concluido' if proxima == len(FASES) else 'pronto'
                con.execute('UPDATE lotes SET situacao = ?, fase = ?, tentativa = NULL WHERE id = ?',
                            (situacao, proxima, lote))

    def relatorio(self, lote):
        with self._transacao() as con:
            atual = self._lote(con, lote)
            linhas = con.execute('SELECT * FROM comprovantes WHERE lote = ? ORDER BY fase', (lote,)).fetchall()
            auxiliar = con.execute(
                'SELECT * FROM confirmacoes_auxiliar WHERE lote = ? ORDER BY fase', (lote,)).fetchall()
        return {
            'empresa': 1, 'automatico': False, 'lote': lote, 'situacao': atual['situacao'],
            'fase_atual': FASES[atual['fase']] if atual['fase'] < len(FASES) else None,
            'fases': [{**json.loads(x['resultado']), 'fase': FASES[x['fase']],
                       'registrado_em': x['registrado_em']} for x in linhas],
            'confirmacoes_auxiliar': [{'fase': FASES[x['fase']], 'operacoes': json.loads(x['operacoes']),
                                        'registrado_em': x['registrado_em']} for x in auxiliar],
        }

    def _tentativa(self, con, lote, tentativa):
        atual = self._lote(con, lote)
        if atual['situacao'] != 'em_execucao' or atual['tentativa'] != tentativa:
            raise LoteBloqueado('Comprovante fora da tentativa em execucao.')
        return atual

    @staticmethod
    def _lote(con, lote):
        atual = con.execute('SELECT * FROM lotes WHERE id = ?', (lote,)).fetchone()
        if atual is None:
            raise LoteBloqueado('Lote desconhecido.')
        return atual
