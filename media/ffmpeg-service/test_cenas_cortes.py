"""Testes unitários da detecção de cortes de cena (cenas_cortes.py)."""

import cenas_cortes as cc


def test_parse_showinfo_e_resumo_ritmo_rapido():
    stderr = """
    [Parsed_showinfo_1] n:0 pts:100 pts_time:0.05 pos:10
    [Parsed_showinfo_1] n:1 pts:200 pts_time:1.80 pos:20
    [Parsed_showinfo_1] n:2 pts:210 pts_time:1.95 pos:22
    [Parsed_showinfo_1] n:3 pts:400 pts_time:3.60 pos:40
    [Parsed_showinfo_1] n:4 pts:600 pts_time:5.40 pos:60
    [Parsed_showinfo_1] n:5 pts:800 pts_time:7.20 pos:80
    """
    cuts = cc.parse_showinfo_cuts(stderr, duration=9.0)
    assert cuts == [1.8, 3.6, 5.4, 7.2]

    info = cc.summarize_shots(cuts, duration=9.0, max_fractions=8)
    assert info["shot_count"] == 5
    assert info["avg_shot_sec"] == 1.8
    assert info["cadence"] == "rapido"
    assert len(info["fractions"]) == 5
    # Ponto médio do primeiro plano (0..1.8 -> 0.9 / 9.0 = 0.1)
    assert info["fractions"][0] == 0.1


def test_plano_unico_gera_fracoes_uniformes():
    info = cc.summarize_shots([], duration=12.0, max_fractions=6)
    assert info["shot_count"] == 1
    assert info["cadence"] == "lento"
    assert len(info["fractions"]) == 4
