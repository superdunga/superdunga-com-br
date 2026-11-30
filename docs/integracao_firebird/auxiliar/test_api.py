"""Focused route tests without a Firebird connection."""

import os
import tempfile
import unittest
from datetime import datetime
from pathlib import Path
from unittest.mock import MagicMock, patch

import est007_api


class AuxiliaryApiTests(unittest.TestCase):
    def setUp(self):
        self.source = patch.dict(os.environ, {"AUXILIAR_SOURCE": "armazem"})
        self.source.start()
        self.addCleanup(self.source.stop)
        self.client = est007_api.app.test_client()

    def test_only_known_tables_and_companies(self):
        self.assertEqual(self.client.get("/schema/est999_auxiliar").status_code, 404)
        self.assertEqual(self.client.get("/dados/est026_auxiliar?empresa=6").status_code, 400)
        self.assertEqual(self.client.get("/contagem/est026_auxiliar?empresa=6").status_code, 400)

    @patch.object(est007_api, "firebird_connection")
    def test_est026_schema(self, connect):
        cursor = MagicMock()
        cursor.fetchall.return_value = [
            ("EMPRESA", 8, 0, 4, None, 0, None),
            ("NFCONTADOR", 8, 0, 4, None, 0, None),
        ]
        connect.return_value.cursor.return_value = cursor
        response = self.client.get("/schema/est026_auxiliar")
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json["fields"], [
            {"name": "EMPRESA", "type": "INT"},
            {"name": "NFCONTADOR", "type": "INT"},
        ])
        self.assertEqual(cursor.execute.call_args.args[1], ("EST026",))

    @patch.object(est007_api, "firebird_connection")
    def test_est026_count_and_pagination(self, connect):
        cursor = MagicMock()
        connect.return_value.cursor.return_value = cursor
        cursor.fetchone.return_value = (14,)
        response = self.client.get("/contagem/est026_auxiliar?empresa=1")
        self.assertEqual(response.json, {"count": 14})
        self.assertEqual(cursor.execute.call_args.args[1], (1,))

        cursor.description = [("EMPRESA",), ("NFCONTADOR",), ("NUMDOC",)]
        cursor.fetchall.return_value = [(1, 12, "123")]
        response = self.client.get("/dados/est026_auxiliar?empresa=1&apos=10&limite=1")
        self.assertEqual(response.json["rows"], [
            {"EMPRESA": 1, "NFCONTADOR": 12, "NUMDOC": "123"}
        ])
        self.assertIn("NFCONTADOR > ?", cursor.execute.call_args.args[0])
        self.assertEqual(cursor.execute.call_args.args[1], (1, 10))

    @patch.object(est007_api, "firebird_connection")
    def test_composite_key_pagination_keeps_items_from_same_sale(self, connect):
        cursor = connect.return_value.cursor.return_value
        cursor.description = [("EMPRESA",), ("ITEMVENDACONTADOR",), ("VENDACONTA",)]
        cursor.fetchall.side_effect = [
            [("EMPRESA",), ("ITEMVENDACONTADOR",), ("VENDACONTA",)],
            [(1, 30, 2)],
        ]
        response = self.client.get("/dados/est008_auxiliar?empresa=1&cursor=30,1&limite=1")
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json["rows"][0]["VENDACONTA"], 2)
        sql, params = cursor.execute.call_args.args
        self.assertIn("ITEMVENDACONTADOR = ? AND VENDACONTA > ?", sql)
        self.assertEqual(params, (1, 30, 30, 1))

    @patch.object(est007_api, "firebird_connection")
    def test_est027_discovers_schema_and_key(self, connect):
        cursor = connect.return_value.cursor.return_value
        cursor.fetchall.side_effect = [
            [("EMPRESA", 8, 0, 4, None, 0, None),
             ("IDITEM", 8, 0, 4, None, 0, None),
             ("QTDE", 16, 1, 8, 18, -8, None),
             ("REGSTAMP", 35, 0, 8, None, 0, None)],
            [("EMPRESA",), ("IDITEM",)],
        ]
        response = self.client.get("/schema/est027_auxiliar")
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json["keys"], ["IDITEM"])
        self.assertEqual([f["type"] for f in response.json["fields"]],
                         ["INT", "INT", "DECIMAL(18,8)", "DATETIME(4)"])

    def test_new_tables_are_not_incremental(self):
        for table in ("est008_auxiliar", "est027_auxiliar", "cr001_auxiliar", "bnc001_auxiliar"):
            with self.assertRaisesRegex(RuntimeError, "Incremental"):
                est007_api.sync_incremental(table, 1, 50)

    @patch.dict(os.environ, {"AUXILIAR_SYNC_TOKEN": "test-token"})
    @patch("requests.Session")
    @patch.object(est007_api.app, "test_client")
    def test_sync_uses_local_client_without_http_server(self, client_factory, session_factory):
        local = client_factory.return_value
        responses = {
            "/schema/est026_auxiliar": {"fields": [
                {"name": "EMPRESA", "type": "INT"},
                {"name": "NFCONTADOR", "type": "INT"},
            ]},
            "/contagem/est026_auxiliar": {"count": 1},
        }

        def get(path, query_string=None):
            body = responses.get(path)
            if path == "/dados/est026_auxiliar":
                body = {"rows": [] if query_string["apos"] else [{"EMPRESA": 1, "NFCONTADOR": 1}]}
            response = MagicMock(status_code=200)
            response.get_json.return_value = body
            return response

        local.get.side_effect = get
        remote = session_factory.return_value
        remote.post.return_value.json.side_effect = [
            {"status": "ok"}, {"status": "ok"}, {"status": "ok"},
            {"status": "ok", "received": 1, "marked_absent": 0},
        ]
        est007_api.sync_auxiliary("est026_auxiliar", 1, 50)
        remote.get.assert_not_called()
        self.assertEqual(remote.post.call_count, 4)

    @patch.dict(os.environ, {"AUXILIAR_SYNC_TOKEN": "test-token"})
    @patch("requests.Session")
    @patch.object(est007_api, "firebird_connection")
    def test_incremental_advances_state_only_after_success(self, connect, session_factory):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {"APPDATA": directory}):
            cursor = connect.return_value.cursor.return_value
            cursor.fetchone.return_value = (datetime(2026, 9, 26, 12, 0),)
            cursor.description = [("EMPRESA",), ("NFCONTADOR",), ("REGSTAMP",)]
            cursor.fetchmany.side_effect = [[(1, 14, datetime(2026, 9, 26, 11, 50))], []]
            response = session_factory.return_value.post.return_value
            response.json.return_value = {"status": "ok"}
            state = Path(directory) / "SuperDungaAuxiliar/state/armazem-est026_auxiliar-1.json"

            response.raise_for_status.side_effect = [None, RuntimeError("network error")]
            with self.assertRaisesRegex(RuntimeError, "network error"):
                est007_api.sync_incremental("est026_auxiliar", 1, 50)
            self.assertFalse(state.exists())

            cursor.fetchmany.side_effect = [[(1, 14, datetime(2026, 9, 26, 11, 50))], []]
            response.raise_for_status.side_effect = None
            est007_api.sync_incremental("est026_auxiliar", 1, 50)
            self.assertEqual(state.read_text(encoding="utf-8"), '{"cutoff": "2026-09-26T11:58:00"}')
            self.assertIn("REGSTAMP >= ? AND REGSTAMP < ?", cursor.execute.call_args.args[0])


if __name__ == "__main__":
    unittest.main()
