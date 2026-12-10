#!/usr/bin/env python3
"""Ponta a ponta das duas rotas de montagem VIVAS (/concat-clips e /shortform) com ffmpeg local.

Sobe o Handler de verdade numa porta local, troca só o que sai da máquina (safe_fetch → cópia de
arquivo local, persist_to_s3 → nada, MEDIA_BASE → pasta temporária) e monta um vídeo com faixa
pronta (music_url, sem chamada paga) e capa (cover_url). Mede o arquivo que a rota devolve:
duração, loudness/pico, fim da música no fim do vídeo e os 5 primeiros quadros.

Sem narração (a narração chama o provedor de voz, que é pago). Pulado sem ffmpeg.
Rodar: python3 -m unittest test_rotas_montagem -v  (na pasta media/ffmpeg-service)
"""
import json
import os
import shutil
import subprocess
import tempfile
import threading
import unittest
import urllib.request
from http.server import HTTPServer

import server
from test_mixagem import FFMPEG, _dur, _r128, _rms_banda, _run, _say

TOKEN = "teste-local"


@unittest.skipUnless(FFMPEG, "ffmpeg não encontrado")
class TestRotasMontagem(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.mkdtemp(prefix="rotas_")
        os.makedirs(os.path.join(cls.tmp, "videos"))
        cls._orig = (server.MEDIA_BASE, server.safe_fetch, server.persist_to_s3, server.SERVICE_TOKEN)
        cls.arquivos = {}

        def fake_fetch(url, dest, **_kw):
            shutil.copy(cls.arquivos[url], dest)
            return dest

        server.MEDIA_BASE = cls.tmp
        server.safe_fetch = fake_fetch
        server.persist_to_s3 = lambda *a, **k: None
        server.SERVICE_TOKEN = TOKEN
        W, H = 360, 640
        for nome, cor in (("c1", "red"), ("c2", "green")):
            p = os.path.join(cls.tmp, nome + ".mp4")
            _run(["-f", "lavfi", "-i", "color=c=%s:s=%dx%d:r=30:d=4" % (cor, W, H), "-c:v", "libx264",
                  "-pix_fmt", "yuv420p", p])
            cls.arquivos["https://media.test/%s.mp4" % nome] = p
        # trilha de 20 s (mais longa que o vídeo de ~8 s): 300 Hz e, no último segundo, 800 Hz
        mus = os.path.join(cls.tmp, "musica.mp3")
        _run(["-f", "lavfi", "-i", "sine=f=300:d=19", "-f", "lavfi", "-i", "sine=f=800:d=1",
              "-filter_complex", "[0:a][1:a]concat=n=2:v=0:a=1,volume=4[a]", "-map", "[a]", mus])
        cls.arquivos["https://media.test/musica.mp3"] = mus
        capa = os.path.join(cls.tmp, "capa.png")
        _run(["-f", "lavfi", "-i", "color=c=blue:s=400x400", "-frames:v", "1", capa])
        cls.arquivos["https://media.test/capa.png"] = capa

        cls.httpd = HTTPServer(("127.0.0.1", 0), server.Handler)
        threading.Thread(target=cls.httpd.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.httpd.shutdown()
        server.MEDIA_BASE, server.safe_fetch, server.persist_to_s3, server.SERVICE_TOKEN = cls._orig
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def _post(self, rota, body):
        req = urllib.request.Request("http://127.0.0.1:%d%s" % (self.httpd.server_port, rota),
                                     data=json.dumps(body).encode(), method="POST",
                                     headers={"X-Service-Token": TOKEN, "Content-Type": "application/json"})
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        with opener.open(req, timeout=300) as r:
            out = json.loads(r.read())
        return os.path.join(self.tmp, "videos", out["filename"])

    def _cores(self, path, n):
        r = subprocess.run(["ffmpeg", "-hide_banner", "-i", path, "-frames:v", str(n), "-vf", "scale=1:1", "-fps_mode", "passthrough",
                            "-f", "rawvideo", "-pix_fmt", "rgb24", "-"], capture_output=True)
        return [tuple(r.stdout[i:i + 3]) for i in range(0, len(r.stdout), 3)]

    def _confere(self, path, nome):
        d = _dur(path)
        i, tp = _r128(path)
        fim = _rms_banda(path, 800, d - 0.8, d - 0.05)
        meio = _rms_banda(path, 800, 1.0, d - 2.0)
        cores = self._cores(path, 7)
        _say("\n%s dur=%.2f s  %.1f LUFS / %.1f dBTP  800Hz fim=%.1f meio=%.1f  quadros=%s"
             % (nome, d, i, tp, fim, meio, cores))
        self.assertAlmostEqual(i, -14.0, delta=1.0)
        self.assertLessEqual(tp, -1.0)
        self.assertGreater(fim, meio + 20.0)  # o fim da faixa caiu no fim do vídeo
        for c in cores[:5]:
            self.assertGreater(c[2], 150, c)  # capa azul
        self.assertLess(cores[5][2], 80, cores)  # o 6º quadro já é o vídeo
        return d

    def test_concat_clips(self):
        out = self._post("/concat-clips", {
            "clip_urls": ["https://media.test/c1.mp4", "https://media.test/c2.mp4"], "aspect": "9:16",
            "music_url": "https://media.test/musica.mp3", "cover_url": "https://media.test/capa.png",
        })
        d = self._confere(out, "/concat-clips")
        self.assertAlmostEqual(d, 8.0, delta=0.4)

    def test_shortform(self):
        out = self._post("/shortform", {
            "beats": [{"clip_url": "https://media.test/c1.mp4"}, {"clip_url": "https://media.test/c2.mp4"}],
            "narration": False, "subtitles": False, "music": False, "aspect": "9:16",
            "music_url": "https://media.test/musica.mp3", "cover_url": "https://media.test/capa.png",
        })
        self._confere(out, "/shortform")

    def test_horizontal_sem_capa_por_padrao(self):
        out = self._post("/concat-clips", {
            "clip_urls": ["https://media.test/c1.mp4", "https://media.test/c2.mp4"], "aspect": "16:9",
            "cover_url": "https://media.test/capa.png",
        })
        self.assertNotIn("_capa", os.path.basename(out))


if __name__ == "__main__":
    unittest.main()
