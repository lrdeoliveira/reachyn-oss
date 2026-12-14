#!/usr/bin/env python3
"""Testes da mixagem por camadas, da trilha casada com o fim e da capa nos primeiros quadros.

Duas partes:
  - unitários das funções puras (texto do grafo, plano da trilha, ganhos) — sem ffmpeg;
  - integração com ffmpeg LOCAL: gera tons e ruído sintéticos, roda o grafo de verdade e MEDE
    o resultado (loudness integrado, pico verdadeiro depois do AAC, nível de cada camada por
    banda de frequência, duração, alinhamento do fim, quadros da capa, áudio intocado).
    Pulados se não houver ffmpeg no PATH.

Rodar: python3 -m unittest test_mixagem -v  (na pasta media/ffmpeg-service)
Para ver os números: MIX_VERBOSE=1 python3 -m unittest test_mixagem -v
"""
import json
import os
import re
import shutil
import subprocess
import tempfile
import unittest

import mixagem as mx

FFMPEG = shutil.which("ffmpeg") and shutil.which("ffprobe")
VERBOSE = bool(os.environ.get("MIX_VERBOSE"))


def _say(*a):
    if VERBOSE:
        print(*a)


# ───────────────────────── unitários (puros) ─────────────────────────

class TestGanho(unittest.TestCase):
    def test_leva_ao_alvo(self):
        self.assertAlmostEqual(mx.ganho_db(-30.0, -16.0), 14.0)
        self.assertAlmostEqual(mx.ganho_db(-9.0, -26.0), -17.0)

    def test_teto(self):
        self.assertEqual(mx.ganho_db(-55.0, -16.0, limite=24.0), 24.0)
        self.assertEqual(mx.ganho_db(-1.0, -40.0, limite=24.0), -24.0)

    def test_silencio_ou_sem_medida_nao_mexe(self):
        self.assertEqual(mx.ganho_db(None, -16.0), 0.0)
        self.assertEqual(mx.ganho_db(-70.0, -16.0), 0.0)


class TestVolumeDaTrilha(unittest.TestCase):
    def test_meio_e_o_padrao_e_as_pontas_dao_a_faixa(self):
        self.assertEqual(mx.volume_da_trilha_db(50), 0.0)
        self.assertEqual(mx.volume_da_trilha_db(0), -12.0)
        self.assertEqual(mx.volume_da_trilha_db(100), 12.0)
        self.assertEqual(mx.volume_da_trilha_db(75), 6.0)

    def test_ausente_invalido_e_fora_da_faixa(self):
        for v in (None, "", "abc", float("nan")):
            self.assertEqual(mx.volume_da_trilha_db(v), 0.0)
        self.assertEqual(mx.volume_da_trilha_db(900), 12.0)
        self.assertEqual(mx.volume_da_trilha_db(-5), -12.0)

    def test_entra_no_ganho_da_camada_de_musica(self):
        base = [{"papel": "voz", "rotulo": "[0:a]", "medido": -20.0}, {"papel": "musica", "rotulo": "[1:a]", "medido": -20.0}]
        alta = [dict(base[0]), dict(base[1], extra_db=mx.volume_da_trilha_db(100))]
        g = lambda fc: float([x for x in fc if x.startswith("[1:a]")][0].split("volume=")[1].split("dB")[0])
        self.assertAlmostEqual(g(mx.grafo_mixagem(alta, 10.0)) - g(mx.grafo_mixagem(base, 10.0)), 12.0)


class TestNiveis(unittest.TestCase):
    def test_env_sobrescreve_e_ignora_lixo(self):
        n = mx.carregar_niveis({"MIX_MUSICA": "-30", "MIX_VOZ": "abc", "MIX_DUCK_RATIO": ""})
        self.assertEqual(n["musica"], -30.0)
        self.assertEqual(n["voz"], mx.NIVEIS_PADRAO["voz"])
        self.assertEqual(n["duck_ratio"], mx.NIVEIS_PADRAO["duck_ratio"])

    def test_ordem_da_regra(self):
        n = mx.NIVEIS_PADRAO
        self.assertGreater(n["voz"], n["musica"])
        self.assertGreater(n["musica"], n["ambiencia"])
        self.assertLessEqual(mx.ALVO_FINAL["TP"], mx.TETO_PICO)


class TestGrafoMixagem(unittest.TestCase):
    def _camadas(self):
        return [
            {"papel": "voz", "rotulo": "[0:a]", "medido": -30.0},
            {"papel": "musica", "rotulo": "[1:a]", "medido": -10.0},
            {"papel": "ambiencia", "rotulo": "[2:a]", "medido": -20.0},
            {"papel": "efeito", "rotulo": "[3:a]", "medido": -18.0, "atraso": 2.5},
        ]

    def test_ganhos_e_ducking(self):
        fc = mx.grafo_mixagem(self._camadas(), 10.0)
        g = ";".join(fc)
        self.assertIn("[0:a]aformat", g)
        self.assertIn("volume=14dB", g)     # voz −30 → −16
        self.assertIn("volume=-16dB", g)    # música −10 → −26
        self.assertIn("volume=-12dB", g)    # ambiência −20 → −32
        self.assertIn("volume=-6dB", g)     # efeito −18 → −24
        self.assertIn("adelay=2500:all=1", g)
        # voz dividida em mix + 2 chaves (música e ambiência); efeito NÃO é duckado
        self.assertIn("asplit=3[vmix][k0][k1]", g)
        self.assertEqual(g.count("sidechaincompress"), 2)
        self.assertTrue(fc[-1].startswith("[vmix]"))
        self.assertIn("amix=inputs=4:duration=first", fc[-1])
        self.assertTrue(fc[-1].endswith("[a]"))
        self.assertEqual(g.count("atrim=end=10"), 4)

    def test_sem_voz_musica_e_protagonista_sem_ducking(self):
        fc = mx.grafo_mixagem([{"papel": "musica", "rotulo": "[1:a]", "medido": -20.0}], 5.0)
        g = ";".join(fc)
        self.assertIn("volume=4dB", g)  # alvo musica_solo −16
        self.assertNotIn("sidechaincompress", g)

    def test_voz_muda_nao_rebaixa_a_trilha(self):
        fc = mx.grafo_mixagem([{"papel": "voz", "rotulo": "[0:a]", "medido": -70.0},
                               {"papel": "musica", "rotulo": "[1:a]", "medido": -20.0}], 5.0)
        self.assertIn("volume=4dB", ";".join(fc))  # alvo musica_solo, não o de fundo

    def test_duas_vozes_viram_uma_chave(self):
        fc = mx.grafo_mixagem([
            {"papel": "voz", "rotulo": "[0:a]", "medido": -16.0},
            {"papel": "voz", "rotulo": "[1:a]", "medido": -16.0},
            {"papel": "musica", "rotulo": "[2:a]", "medido": -26.0},
        ], 5.0)
        g = ";".join(fc)
        self.assertIn("[c0][c1]amix=inputs=2", g)
        self.assertIn("[vz]asplit=2[vmix][k0]", g)

    def test_normalizacao_entra_no_fim(self):
        fc = mx.grafo_mixagem([{"papel": "voz", "rotulo": "[0:a]", "medido": -16.0}], 5.0,
                              normalizacao=mx.loudnorm_medir())
        self.assertIn("normalize=0,loudnorm=I=-14:TP=-1.5:LRA=11:print_format=json,aresample=44100[a]", fc[-1])

    def test_papel_invalido(self):
        with self.assertRaises(ValueError):
            mx.grafo_mixagem([{"papel": "bateria", "rotulo": "[0:a]"}], 5.0)


class TestLoudnorm(unittest.TestCase):
    def test_segunda_passagem_linear(self):
        f = mx.loudnorm_aplicar({"input_i": "-20.5", "input_tp": "-3.2", "input_lra": "6.1",
                                 "input_thresh": "-30.9", "target_offset": "9.4"})
        self.assertIn("measured_I=-20.5", f)
        self.assertIn("measured_thresh=-30.9", f)
        self.assertIn("linear=true", f)
        self.assertNotIn("offset", f)     # o offset do modo dinâmico da 1ª passagem estourava o alvo

    def test_limitador_so_quando_o_ganho_estoura_o_pico(self):
        # pico −9 + 6,5 dB de ganho = −2,5: cabe sob −1,5, sem limitador
        self.assertIsNone(mx.ganho_com_limitador({"input_i": "-20.5", "input_tp": "-9", "input_lra": "6",
                                                  "input_thresh": "-31"}))
        g = mx.ganho_com_limitador({"input_i": "-24", "input_tp": "1.0", "input_lra": "3", "input_thresh": "-34"})
        self.assertEqual(g, 10.0)
        self.assertIsNone(mx.ganho_com_limitador({}))
        f = mx.cadeia_limitador(g)
        self.assertTrue(f.startswith("volume=10dB,alimiter=limit="))  # ganho ANTES do limitador
        self.assertIn("level=false", f)
        self.assertIn("latency=true", f)  # sem atraso: voz e legenda não se mexem

    def test_medida_ruim_cai_na_passagem_unica(self):
        self.assertEqual(mx.loudnorm_aplicar({}), "loudnorm=I=-14:TP=-1.5:LRA=11")
        self.assertEqual(mx.loudnorm_aplicar({"input_i": "-inf", "input_tp": "-inf", "input_lra": "0",
                                              "input_thresh": "-70"}), "loudnorm=I=-14:TP=-1.5:LRA=11")

    def test_le_json_do_stderr(self):
        err = 'lixo\n[Parsed_loudnorm_0 @ 0x1]\n{\n\t"input_i" : "-23.01",\n\t"input_tp" : "-5.00"\n}\nfim'
        self.assertEqual(mx.ler_json_loudnorm(err)["input_i"], "-23.01")
        self.assertIsNone(mx.ler_json_loudnorm("nada"))


class TestPlanoTrilha(unittest.TestCase):
    def test_longa_corta_o_inicio(self):
        p = mx.plano_trilha(40.0, 30.0)
        self.assertEqual(p["modo"], "cortar_inicio")
        self.assertAlmostEqual(p["inicio"], 10.0)

    def test_curta_repete_o_bastante(self):
        p = mx.plano_trilha(10.0, 34.0)
        self.assertEqual(p["modo"], "repetir")
        # comprimento com as emendas cobre o vídeo
        self.assertGreaterEqual(p["copias"] * 10.0 - (p["copias"] - 1) * p["emenda"], 34.0)
        self.assertEqual(p["copias"], 4)

    def test_faixa_curtissima_emenda_proporcional(self):
        p = mx.plano_trilha(1.2, 5.0)
        self.assertAlmostEqual(p["emenda"], 0.4)

    def test_grafo_longa(self):
        fc = mx.grafo_trilha_casada("[1:a]", "[mc]", 40.0, 30.0)
        self.assertEqual(len(fc), 1)
        self.assertIn("atrim=start=10", fc[0])
        self.assertIn("afade=t=in", fc[0])
        self.assertIn("pow(10,2*min(1,(t-27)/3)/20)", fc[0])

    def test_grafo_curta(self):
        fc = mx.grafo_trilha_casada("[1:a]", "[mc]", 10.0, 34.0)
        self.assertTrue(fc[0].startswith("[1:a]asplit=4"))
        # Sem acrossfade (no ffmpeg 7.1 ele corta a faixa vinda do mesmo asplit): 3 emendas =
        # 3 cópias com fade-in, atrasadas, somadas num amix sem normalizar.
        self.assertEqual(sum("acrossfade" in s for s in fc), 0)
        self.assertEqual(sum("afade=t=in:st=0" in s for s in fc), 3)
        self.assertEqual(sum("adelay=" in s for s in fc), 3)
        self.assertTrue(any("amix=inputs=4:duration=longest:normalize=0" in s for s in fc))
        self.assertIn("afade=t=out:st=32:d=2[mc]", fc[-1])


class TestCapa(unittest.TestCase):
    def test_padrao_por_formato(self):
        self.assertTrue(mx.capa_padrao_ligada("9:16"))
        self.assertTrue(mx.capa_padrao_ligada(None))
        self.assertFalse(mx.capa_padrao_ligada("16:9"))

    def test_grafo(self):
        g = mx.grafo_capa(1080, 1920)
        self.assertIn("crop=1080:1920", g)
        self.assertIn("enable='lt(n,5)'", g)
        self.assertIn("lt(n,30)", mx.grafo_capa(10, 10, 999))


# ───────────────────────── integração (ffmpeg real) ─────────────────────────

def _run(args):
    r = subprocess.run(["ffmpeg", "-hide_banner", "-nostats", "-y"] + args, capture_output=True, text=True)
    if r.returncode != 0:
        raise RuntimeError(r.stderr[-800:])
    return r


def _dur(path):
    r = subprocess.run(["ffprobe", "-v", "quiet", "-print_format", "json", "-show_format", path],
                       capture_output=True, text=True)
    return float(json.loads(r.stdout)["format"]["duration"])


def _rms_banda(path, freq, ini, fim):
    """RMS (dB) só da banda em torno de `freq` entre ini e fim — separa as camadas do mix."""
    bp = "bandpass=f=%d:width_type=q:w=6" % freq
    r = subprocess.run(["ffmpeg", "-hide_banner", "-nostats", "-i", path, "-vn", "-af",
                        "atrim=%s:%s,%s,%s,astats=measure_perchannel=none" % (ini, fim, bp, bp),
                        "-f", "null", "-"], capture_output=True, text=True)
    m = re.findall(r"RMS level dB:\s*(-?[\d.]+|-inf)", r.stderr)
    return float(m[-1]) if m and m[-1] != "-inf" else -120.0


def _r128(path):
    """(integrado LUFS, pico verdadeiro dBTP) pelo ebur128 do ffmpeg."""
    r = subprocess.run(["ffmpeg", "-hide_banner", "-nostats", "-i", path, "-vn", "-af",
                        "ebur128=peak=true", "-f", "null", "-"], capture_output=True, text=True)
    i = float(re.findall(r"I:\s*(-?[\d.]+) LUFS", r.stderr)[-1])
    tp = float(re.findall(r"Peak:\s*(-?[\d.]+) dBFS", r.stderr)[-1])
    return i, tp


@unittest.skipUnless(FFMPEG, "ffmpeg não encontrado")
class TestMixagemMedida(unittest.TestCase):
    """Voz BAIXA (pico −36 dBFS) contra música ALTA (pico −1 dBFS): o pior caso real (TTS
    baixo + trilha gerada alta). O gerador sine do ffmpeg sai em 1/8 (−18 dB); os volumes compensam. Voz = 1 kHz falando 0–2 s, 3–5 s, 6–8 s; música = 150 Hz contínua;
    ambiência = 4 kHz contínua; efeito = 2,5 kHz em 8,5 s."""

    D = 10.0

    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.mkdtemp(prefix="mixtest_")
        t = cls.tmp
        cls.voz = os.path.join(t, "voz.wav")
        cls.mus = os.path.join(t, "mus.wav")
        cls.amb = os.path.join(t, "amb.wav")
        cls.fx = os.path.join(t, "fx.wav")
        _run(["-f", "lavfi", "-i", "sine=f=1000:d=%s:sample_rate=48000" % cls.D, "-af",
              "volume='if(lt(mod(t,3),2),0.128,0)':eval=frame", cls.voz])
        _run(["-f", "lavfi", "-i", "sine=f=150:d=%s:sample_rate=48000" % cls.D, "-af", "volume=7", cls.mus])
        _run(["-f", "lavfi", "-i", "sine=f=4000:d=%s:sample_rate=48000" % cls.D, "-af", "volume=3", cls.amb])
        _run(["-f", "lavfi", "-i", "sine=f=2500:d=0.5:sample_rate=48000", "-af", "volume=2", cls.fx])

        # ── ANTES: o mix ingênuo (soma crua, como estaria sem a regra) ──
        cls.antes = os.path.join(t, "antes.wav")
        _run(["-i", cls.voz, "-i", cls.mus, "-i", cls.amb,
              "-filter_complex", "[0:a][1:a][2:a]amix=inputs=3:normalize=0[a]", "-map", "[a]", cls.antes])

        # ── DEPOIS: camadas medidas + ducking + loudnorm em 2 passagens ──
        camadas = [
            {"papel": "voz", "rotulo": "[0:a]", "medido": mx.medir_lufs(cls.voz)},
            {"papel": "musica", "rotulo": "[1:a]", "medido": mx.medir_lufs(cls.mus)},
            {"papel": "ambiencia", "rotulo": "[2:a]", "medido": mx.medir_lufs(cls.amb)},
            {"papel": "efeito", "rotulo": "[3:a]", "medido": mx.medir_lufs(cls.fx), "atraso": 8.5},
        ]
        cls.medidas_camadas = {c["papel"]: c["medido"] for c in camadas}
        inputs = ["-i", cls.voz, "-i", cls.mus, "-i", cls.amb, "-i", cls.fx]
        fc, cls.medidas_passo1 = mx.mixar_duas_passagens(inputs, camadas, cls.D)
        cls.depois = os.path.join(t, "depois.m4a")  # AAC: o pico é medido DEPOIS do codec
        _run(inputs + ["-filter_complex", ";".join(fc), "-map", "[a]", "-c:a", "aac", "-b:a", "192k", cls.depois])

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def test_antes_a_voz_perdia(self):
        voz = _rms_banda(self.antes, 1000, 0.3, 1.7)
        mus = _rms_banda(self.antes, 150, 0.3, 1.7)
        _say("\nANTES  voz=%.1f dB  música=%.1f dB  (voz−música=%.1f)" % (voz, mus, voz - mus))
        self.assertLess(voz, mus)

    def test_voz_acima_da_musica(self):
        voz = _rms_banda(self.depois, 1000, 0.3, 1.7)
        mus_fala = _rms_banda(self.depois, 150, 0.3, 1.7)
        _say("DEPOIS voz=%.1f dB  música sob a voz=%.1f dB  (voz−música=%.1f)" % (voz, mus_fala, voz - mus_fala))
        self.assertGreaterEqual(voz - mus_fala, 10.0)

    def test_ducking_musica_sobe_na_pausa(self):
        mus_fala = _rms_banda(self.depois, 150, 3.5, 4.8)
        mus_pausa = _rms_banda(self.depois, 150, 5.4, 5.95)
        _say("DUCKING música na fala=%.1f  na pausa=%.1f  (atenuação=%.1f dB)" % (mus_fala, mus_pausa, mus_pausa - mus_fala))
        self.assertGreaterEqual(mus_pausa - mus_fala, 3.0)

    def test_ambiencia_abaixo_da_musica(self):
        mus = _rms_banda(self.depois, 150, 2.3, 2.9)
        amb = _rms_banda(self.depois, 4000, 2.3, 2.9)
        _say("PAUSA  música=%.1f  ambiência=%.1f" % (mus, amb))
        self.assertLess(amb, mus - 3.0)

    def test_efeito_entra_no_instante(self):
        antes = _rms_banda(self.depois, 2500, 7.9, 8.4)
        durante = _rms_banda(self.depois, 2500, 8.55, 8.95)
        self.assertGreater(durante, antes + 20.0)

    def test_loudness_final_e_pico(self):
        i_antes, tp_antes = _r128(self.antes)
        i, tp = _r128(self.depois)
        _say("LOUDNESS antes=%.1f LUFS / %.1f dBTP   depois(AAC)=%.1f LUFS / %.1f dBTP   camadas=%s"
             % (i_antes, tp_antes, i, tp, self.medidas_camadas))
        self.assertIsNotNone(self.medidas_passo1)
        self.assertAlmostEqual(i, mx.ALVO_FINAL["I"], delta=1.0)
        self.assertLessEqual(tp, mx.TETO_PICO)

    def test_duracao_preservada(self):
        self.assertAlmostEqual(_dur(self.depois), self.D, delta=0.06)


@unittest.skipUnless(FFMPEG, "ffmpeg não encontrado")
class TestPicoComTransientes(unittest.TestCase):
    """Sinal com pico alto e loudness baixo (estalos sobre ruído): obriga o loudnorm a subir o
    nível SEM estourar o pico verdadeiro — o caso em que a 2ª passagem cai para o modo dinâmico."""

    def test_pico_respeitado_depois_do_aac(self):
        tmp = tempfile.mkdtemp(prefix="picotest_")
        try:
            src = os.path.join(tmp, "src.wav")
            _run(["-f", "lavfi", "-i", "anoisesrc=d=8:c=pink:a=0.3:sample_rate=48000", "-f", "lavfi", "-i",
                  "aevalsrc='if(lt(mod(t,0.5),0.002),0.98,0)':d=8:s=48000",
                  "-filter_complex", "[0:a][1:a]amix=inputs=2:normalize=0[a]", "-map", "[a]", src])
            camadas = [{"papel": "voz", "rotulo": "[0:a]", "medido": mx.medir_lufs(src)}]
            fc, _ = mx.mixar_duas_passagens(["-i", src], camadas, 8.0)
            out = os.path.join(tmp, "out.m4a")
            _run(["-i", src, "-filter_complex", ";".join(fc), "-map", "[a]", "-c:a", "aac", "-b:a", "192k", out])
            i0, tp0 = _r128(src)
            i, tp = _r128(out)
            _say("\nTRANSIENTES antes=%.1f LUFS / %.1f dBTP  depois(AAC)=%.1f LUFS / %.1f dBTP" % (i0, tp0, i, tp))
            self.assertAlmostEqual(i, mx.ALVO_FINAL["I"], delta=1.0)
            self.assertLessEqual(tp, mx.TETO_PICO)
        finally:
            shutil.rmtree(tmp, ignore_errors=True)


@unittest.skipUnless(FFMPEG, "ffmpeg não encontrado")
class TestTrilhaCasadaMedida(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.mkdtemp(prefix="trilhatest_")

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def _casar(self, src, dm, dv, nome):
        out = os.path.join(self.tmp, nome)
        fc = mx.grafo_trilha_casada("[0:a]", "[a]", dm, dv)
        _run(["-i", src, "-filter_complex", ";".join(fc), "-map", "[a]", out])
        return out

    def test_faixa_longa_fim_coincide(self):
        # 10 s: 300 Hz até 9 s e um "acorde final" de 800 Hz no último segundo.
        src = os.path.join(self.tmp, "longa.wav")
        _run(["-f", "lavfi", "-i", "sine=f=300:d=9:sample_rate=48000", "-f", "lavfi", "-i",
              "sine=f=800:d=1:sample_rate=48000", "-filter_complex", "[0:a][1:a]concat=n=2:v=0:a=1,volume=0.5[a]",
              "-map", "[a]", src])
        out = self._casar(src, _dur(src), 6.0, "longa_out.wav")
        d = _dur(out)
        fim = _rms_banda(out, 800, 5.15, 5.95)
        meio = _rms_banda(out, 800, 1.0, 4.0)
        ini = _rms_banda(out, 300, 0.0, 0.15)
        cheio = _rms_banda(out, 300, 1.5, 2.5)
        sobe = _rms_banda(out, 300, 4.6, 4.95)
        _say("\nTRILHA LONGA  dur=%.3f s (vídeo 6.000)  final 800Hz no fim=%.1f dB / no meio=%.1f dB  "
             "fade-in %.1f→%.1f dB  subida %.1f→%.1f dB" % (d, fim, meio, ini, cheio, cheio, sobe))
        self.assertAlmostEqual(d, 6.0, delta=0.03)
        self.assertGreater(fim, meio + 30.0)   # o "fim" da música está no fim do vídeo
        self.assertLess(ini, cheio - 3.0)      # fade-in curto
        self.assertGreater(sobe, cheio + 0.5)  # leve subida no final

    def test_faixa_curta_repete_sem_buraco(self):
        src = os.path.join(self.tmp, "curta.wav")
        _run(["-f", "lavfi", "-i", "anoisesrc=d=2.5:c=pink:sample_rate=48000:a=0.3", src])
        out = self._casar(src, _dur(src), 7.0, "curta_out.wav")
        d = _dur(out)
        janelas = [_rms_banda(out, 1000, x / 4.0, x / 4.0 + 0.25) for x in range(0, 20)]  # 0–5 s
        fim = _rms_banda(out, 1000, 6.85, 7.0)
        mediana = sorted(janelas)[len(janelas) // 2]
        _say("TRILHA CURTA dur=%.3f s (vídeo 7.000)  janelas 0–5 s: min %.1f / mediana %.1f / max %.1f dB  "
             "últimos 0,15 s=%.1f dB" % (d, min(janelas), mediana, max(janelas), fim))
        self.assertAlmostEqual(d, 7.0, delta=0.03)
        self.assertGreater(min(janelas), mediana - 4.0)  # emenda sem buraco
        self.assertLess(fim, mediana - 10.0)             # fecha com fade-out


@unittest.skipUnless(FFMPEG, "ffmpeg não encontrado")
class TestFaixaDeAudioInteira(unittest.TestCase):
    """Regressão de 2026-12-12: com o vídeo refeito no mesmo comando da mixagem (atraso de
    quadros do Vox), a faixa de áudio saía declarando 3 s num vídeo de 30 s."""

    def _dur(self, path, tipo):
        r = subprocess.run(["ffprobe", "-v", "error", "-select_streams", tipo + ":0", "-show_entries",
                            "stream=duration", "-of", "csv=p=0", path], capture_output=True, text=True)
        return float(r.stdout.strip())

    def test_audio_dura_o_video_com_filtro_de_video(self):
        d = tempfile.mkdtemp()
        video, musica, saida = os.path.join(d, "v.mp4"), os.path.join(d, "m.mp3"), os.path.join(d, "o.mp4")
        subprocess.run(["ffmpeg", "-y", "-v", "error", "-f", "lavfi", "-i", "testsrc=s=270x480:r=24:d=12",
                        "-f", "lavfi", "-i", "sine=f=220:d=12", "-c:v", "libx264", "-preset", "ultrafast",
                        "-pix_fmt", "yuv420p", "-c:a", "aac", "-ar", "44100", "-ac", "2", video], check=True)
        subprocess.run(["ffmpeg", "-y", "-v", "error", "-f", "lavfi", "-i", "sine=f=440:d=13", "-ac", "2", musica], check=True)
        inputs = ["-i", video, "-i", musica]
        extras = mx.grafo_trilha_casada("[1:a]", "[mcasada]", 13.0, 12.0, prefixo="tm")
        camadas = [{"papel": "voz", "rotulo": "[0:a]", "medido": mx.medir_lufs(video), "pre": "highpass=f=80"},
                   {"papel": "musica", "rotulo": "[mcasada]", "medido": mx.medir_lufs(musica)}]
        fc, _ = mx.mixar_duas_passagens(inputs, camadas, 12.0, extras=extras)
        r = mx.mixar_e_juntar(inputs, fc, saida, vf="fps=12",
                              venc=["-c:v", "libx264", "-preset", "ultrafast", "-pix_fmt", "yuv420p", "-r", "24"])
        self.assertEqual(r.returncode, 0, r.stderr[-300:])
        self.assertFalse(os.path.exists(saida + ".mix.m4a"))
        _say("vídeo", self._dur(saida, "v"), "áudio", self._dur(saida, "a"))
        self.assertAlmostEqual(self._dur(saida, "a"), self._dur(saida, "v"), delta=0.25)


@unittest.skipUnless(FFMPEG, "ffmpeg não encontrado")
class TestCapaMedida(unittest.TestCase):
    W, H = 360, 640

    @classmethod
    def setUpClass(cls):
        cls.tmp = tempfile.mkdtemp(prefix="capatest_")
        cls.video = os.path.join(cls.tmp, "v.mp4")
        cls.capa = os.path.join(cls.tmp, "capa.png")
        cls.out = os.path.join(cls.tmp, "out.mp4")
        _run(["-f", "lavfi", "-i", "color=c=red:s=%dx%d:r=30:d=3" % (cls.W, cls.H), "-f", "lavfi", "-i",
              "sine=f=440:d=3", "-c:v", "libx264", "-pix_fmt", "yuv420p", "-c:a", "aac", "-shortest", cls.video])
        _run(["-f", "lavfi", "-i", "color=c=blue:s=500x500", "-frames:v", "1", cls.capa])  # quadrada: testa o recorte
        cls.ok = mx.aplicar_capa(cls.video, cls.capa, cls.out, cls.W, cls.H)

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    def _cores(self, path, n):
        r = subprocess.run(["ffmpeg", "-hide_banner", "-i", path, "-frames:v", str(n), "-vf", "scale=1:1", "-fps_mode", "passthrough",
                            "-f", "rawvideo", "-pix_fmt", "rgb24", "-"], capture_output=True)
        b = r.stdout
        return [tuple(b[i:i + 3]) for i in range(0, len(b), 3)]

    def _md5_audio(self, path):
        r = subprocess.run(["ffmpeg", "-hide_banner", "-i", path, "-map", "0:a", "-c", "copy", "-f", "md5", "-"],
                           capture_output=True, text=True)
        return r.stdout.strip()

    def test_cinco_primeiros_quadros_sao_a_capa(self):
        self.assertTrue(self.ok)
        cores = self._cores(self.out, 8)
        _say("\nCAPA quadros 0–7 (RGB):", cores)
        for c in cores[:5]:
            self.assertGreater(c[2], 150, c)  # azul
            self.assertLess(c[0], 80, c)
        for c in cores[5:8]:
            self.assertGreater(c[0], 150, c)  # vermelho de volta
            self.assertLess(c[2], 80, c)

    def test_audio_e_duracao_intocados(self):
        self.assertEqual(self._md5_audio(self.out), self._md5_audio(self.video))
        self.assertAlmostEqual(_dur(self.out), _dur(self.video), delta=0.05)


if __name__ == "__main__":
    unittest.main()
