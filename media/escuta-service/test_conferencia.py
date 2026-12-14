import unittest
from conferencia import avaliar, normalizar


class TestConferencia(unittest.TestCase):
    def test_igual_com_acento_e_pontuacao(self):
        r = avaliar("Você já parou para pensar nisso? É simples.", "voce ja parou pra pensar nisso e simples", "pt-BR", "pt", 0.98)
        self.assertTrue(r["ok"], r)

    def test_idioma_errado(self):
        r = avaliar("Minha cabeça dói, eu saí da estrada.", "My head hurts, I left the road.", "pt", "en", 0.95)
        self.assertFalse(r["ok"])
        self.assertIn("idioma", r["motivo"])

    def test_trecho_faltando(self):
        r = avaliar("O sol nasce todo dia no leste e se põe no oeste, iluminando o planeta inteiro.",
                    "o sol nasce todo dia", "pt", "pt", 0.99)
        self.assertFalse(r["ok"])

    def test_numeros_nao_contam(self):
        r = avaliar("Em 2026 vendemos 300 unidades no Brasil inteiro.", "em dois mil e vinte e seis vendemos trezentas unidades no brasil inteiro", "pt", "pt", 0.99)
        self.assertTrue(r["ok"], r)

    def test_audio_mudo(self):
        self.assertFalse(avaliar("Bom dia a todos vocês aqui.", "", "pt", "pt", 0.5)["ok"])

    def test_texto_curto_nao_reprova(self):
        self.assertTrue(avaliar("Olá!", "ola tudo", "pt", "pt", 0.9)["ok"])

    def test_marcacoes_saem(self):
        self.assertEqual(normalizar("[sussurrando] Fica quieta, Clara."), ["fica", "quieta", "clara"])


if __name__ == "__main__":
    unittest.main()


class TestTrechos(unittest.TestCase):
    def test_frase_em_ingles_no_meio(self):
        from conferencia import trechos_estrangeiros
        frases = [
            {"inicio": 0.0, "fim": 1.3, "idioma": "es", "prob": 0.72, "texto": "Ai, minha cabeça!"},
            {"inicio": 1.7, "fim": 4.2, "idioma": "pt", "prob": 0.89, "texto": "Eu saí da estrada."},
            {"inicio": 4.4, "fim": 6.5, "idioma": "en", "prob": 0.98, "texto": "Preciso de ajuda."},
        ]
        r = trechos_estrangeiros(frases, "pt-BR")
        self.assertEqual([f["inicio"] for f in r], [4.4])
