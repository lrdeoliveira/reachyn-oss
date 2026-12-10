#!/usr/bin/env python3
"""Voz do canal: legenda com a grafia original no tempo da fala. Rodar: python3 -m unittest test_pronuncia -v"""
import unittest

import pronuncia


class LegendaOriginal(unittest.TestCase):
    def test_sem_mapa_devolve_intacto(self):
        w = [("Oi", 0.0, 0.2)]
        self.assertIs(pronuncia.legenda_original(w, None), w)

    def test_trecho_trocado_ocupa_o_tempo_real_da_fala(self):
        # "Custa R$ 50 hoje." falado como "Custa cinquenta reais hoje."
        words = [("Custa", 0.0, 0.4), ("cinquenta", 0.5, 1.0), ("reais", 1.0, 1.4), ("hoje.", 1.5, 1.9)]
        mapa = [["Custa", "Custa"], ["R$ 50", "cinquenta reais"], ["hoje.", "hoje."]]
        out = pronuncia.legenda_original(words, mapa)
        self.assertEqual([w[0] for w in out], ["Custa", "R$", "50", "hoje."])
        self.assertEqual(out[0], ("Custa", 0.0, 0.4))
        self.assertEqual(out[1], ("R$", 0.5, 0.95))
        self.assertEqual(out[2], ("50", 0.95, 1.4))
        self.assertEqual(out[3], ("hoje.", 1.5, 1.9))

    def test_contagem_diferente_espalha_o_texto_exibido(self):
        words = [("i", 0.0, 0.1), ("a", 0.1, 0.2)]  # a voz partiu diferente do esperado
        out = pronuncia.legenda_original(words, [["IA", "i a b"]])
        self.assertEqual([w[0] for w in out], ["IA"])
        self.assertEqual((out[0][1], out[0][2]), (0.0, 0.2))

    def test_texto_para_voz(self):
        self.assertEqual(pronuncia.texto_para_voz({"script": "R$ 5", "say": "cinco reais"}), "cinco reais")
        self.assertEqual(pronuncia.texto_para_voz({"script": "Oi"}), "Oi")


class Velocidade(unittest.TestCase):
    def test_sem_velocidade_nao_muda_o_body(self):
        s = {"stability": 0.5}
        self.assertIs(pronuncia.com_velocidade(s, 0), s)
        self.assertIs(pronuncia.com_velocidade(s, 1.0), s)
        self.assertNotIn("speed", s)

    def test_prende_ao_limite_do_motor(self):
        self.assertEqual(pronuncia.com_velocidade({}, 1.15)["speed"], 1.15)
        self.assertEqual(pronuncia.com_velocidade({}, 1.3)["speed"], 1.2)
        self.assertEqual(pronuncia.com_velocidade({}, 0.5)["speed"], 0.7)


if __name__ == "__main__":
    unittest.main()
