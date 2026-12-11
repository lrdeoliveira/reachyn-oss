"""Testes unitários das legendas dinâmicas word-level ASS (legendas_ass.py)."""

import legendas_ass as lass


def test_agrupar_palavras_por_limite_e_pausa():
    words = [
        {"word": "O", "start": 0.0, "end": 0.15},
        {"word": "custo", "start": 0.16, "end": 0.45},
        {"word": "caiu", "start": 0.46, "end": 0.80},
        {"word": "pela", "start": 0.82, "end": 1.05},
        # pausa longa (1.2s) força nova frase mesmo antes do limite
        {"word": "metade", "start": 2.25, "end": 2.70},
        {"word": "hoje", "start": 2.72, "end": 3.00},
    ]
    phrases = lass.agrupar_palavras(words, words_per_line=3, gap_threshold=0.75)
    assert len(phrases) == 3
    assert phrases[0]["text"] == "O custo caiu"
    assert phrases[1]["text"] == "pela"
    assert phrases[2]["text"] == "metade hoje"


def test_escape_ass_evita_injecao_de_tags():
    words = [
        {"word": "{\\an8}Ola\nMundo", "start": 0.0, "end": 0.5},
    ]
    ass_text, count = lass.gerar_ass_word_level(words, width=1080, height=1920)
    assert count == 1
    assert "{\\an8}" not in ass_text
    assert "(\\\\an8)Ola Mundo" in ass_text


def test_gerar_ass_word_level_destaca_palavra_ativa_e_safe_area_vertical():
    words = [
        {"word": "Novo", "start": 0.0, "end": 0.4},
        {"word": "estilo", "start": 0.4, "end": 0.8},
        {"word": "Vox", "start": 0.8, "end": 1.2},
    ]
    ass_text, count = lass.gerar_ass_word_level(
        words,
        width=1080,
        height=1920,
        style_opts={"preset": "reels_impacto", "subtitle_accent_color": "#FFE600"},
    )
    assert count == 1
    assert "PlayResX: 1080" in ass_text
    assert "PlayResY: 1920" in ass_text
    # Margem vertical segura em 9:16 (~18% de 1920 = 346)
    assert ",346,1" in ass_text
    # Cor de destaque #FFE600 em BGR ASS = &H00E6FF&
    assert "{\\c&H00E6FF&}NOVO{\\r} ESTILO VOX" in ass_text
    assert "NOVO {\\c&H00E6FF&}ESTILO{\\r} VOX" in ass_text
    assert "NOVO ESTILO {\\c&H00E6FF&}VOX{\\r}" in ass_text


def test_gerar_ass_horizontal_e_lista_vazia():
    ass_empty, count_empty = lass.gerar_ass_word_level([], width=1920, height=1080)
    assert count_empty == 0
    assert "PlayResX: 1920" in ass_empty
    assert "Dialogue:" not in ass_empty

    words = [{"word": "Teste", "start": 1.0, "end": 1.0}]
    ass_h, count_h = lass.gerar_ass_word_level(words, width=1920, height=1080, style_opts={"preset": "minimal"})
    assert count_h == 1
    # 10% de 1080 = 108
    assert ",108,1" in ass_h
    assert "0:00:01.00,0:00:01.12" in ass_h
