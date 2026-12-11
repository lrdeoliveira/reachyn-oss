"""Testes do ajudante de voz da HeyGen (sem rede: `abrir` falso)."""
import base64
import json
import os
import unittest

import voz_heygen as vh


class VozHeygenTest(unittest.TestCase):
    def setUp(self):
        os.environ["HEYGEN_API_KEY"] = "chave-teste"

    def tearDown(self):
        os.environ.pop("HEYGEN_API_KEY", None)

    def test_reconhece_so_os_modelos_da_heygen(self):
        self.assertTrue(vh.e_heygen("heygen-voice-1"))
        self.assertTrue(vh.e_heygen(" HeyGen-Voice-1-Turbo "))
        self.assertFalse(vh.e_heygen("eleven_multilingual_v2"))
        self.assertFalse(vh.e_heygen("heygen-voice-1-turbo-free"))
        self.assertFalse(vh.e_heygen(None))

    def test_pedido_idioma_curto_mp3_e_velocidade_presa(self):
        b = vh.montar_pedido("Olá", "v1", "heygen-voice-1", "pt-BR", 3.0)
        self.assertEqual(b["language"], "pt")
        self.assertEqual(b["output_format"]["encoding"], "mp3")
        self.assertEqual(b["speed"], 2.0)
        self.assertTrue(b["with_timestamps"])
        sem = vh.montar_pedido("Olá", "v1", "heygen-voice-1", None, 1.0, with_ts=False)
        self.assertNotIn("language", sem)
        self.assertNotIn("speed", sem)
        self.assertFalse(sem["with_timestamps"])

    def test_sintetizar_devolve_formato_do_provedor_padrao(self):
        pedidos = []

        def abrir(req, timeout):
            pedidos.append(req)
            if req.full_url == vh.URL:
                self.assertEqual(req.get_header("X-api-key"), "chave-teste")
                corpo = json.loads(req.data)
                self.assertEqual(corpo["voice_id"], "voz-1")
                return json.dumps({"audio_url": "https://cdn.exemplo/a.mp3", "duration": 0.5,
                                   "original_characters": [
                                       {"text": "O", "start_time": 0.0, "end_time": 0.1},
                                       {"text": "i", "start_time": 0.1, "end_time": 0.2}]}).encode()
            return b"MP3"

        d = vh.sintetizar("Oi", "voz-1", "heygen-voice-1", "pt-BR", abrir=abrir)
        self.assertEqual(base64.b64decode(d["audio_base64"]), b"MP3")
        self.assertEqual(d["alignment"]["characters"], ["O", "i"])
        self.assertEqual(d["alignment"]["character_end_times_seconds"], [0.1, 0.2])
        self.assertEqual(len(pedidos), 2)

    def test_resposta_embrulhada_em_data(self):
        def abrir(req, timeout):
            if req.full_url == vh.URL:
                return json.dumps({"data": {"audio_url": "https://cdn.exemplo/b.mp3"}}).encode()
            return b"X"
        self.assertEqual(base64.b64decode(vh.sintetizar("a", "v", "heygen-voice-1-turbo", abrir=abrir)["audio_base64"]), b"X")

    def test_sem_chave_ou_sem_voz_falha_sem_citar_provedor(self):
        os.environ.pop("HEYGEN_API_KEY")
        with self.assertRaises(RuntimeError) as e:
            vh.sintetizar("a", "v", "heygen-voice-1")
        self.assertNotIn("heygen", str(e.exception).lower())
        os.environ["HEYGEN_API_KEY"] = "k"
        with self.assertRaises(RuntimeError):
            vh.sintetizar("a", "", "heygen-voice-1")


class AliasNoServidorTest(unittest.TestCase):
    """O alias do módulo no server.py não pode colidir com nome local de nenhuma função: um
    `vw, vh = ...` no handler fez o Python tratar `vh` como local e a voz quebrou em produção
    (2026-12-11, "cannot access free variable")."""

    def test_alias_nunca_atribuido_localmente(self):
        import ast
        src = open(os.path.join(os.path.dirname(__file__), "server.py")).read()
        arvore = ast.parse(src)
        alias = [a.asname for n in ast.walk(arvore) if isinstance(n, ast.Import)
                 for a in n.names if a.name == "voz_heygen"]
        self.assertEqual(len(alias), 1)
        atribuidos = {n.id for n in ast.walk(arvore) if isinstance(n, ast.Name) and isinstance(n.ctx, ast.Store)}
        self.assertNotIn(alias[0], atribuidos)


if __name__ == "__main__":
    unittest.main()
