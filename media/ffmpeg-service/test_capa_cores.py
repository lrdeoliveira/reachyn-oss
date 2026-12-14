"""Cores do título da capa (paleta do canal) — só #RRGGBB passa para o filtro do ffmpeg."""

from server import cores_da_capa


def test_sem_cores_fica_no_padrao():
    assert cores_da_capa(None) == {"texto": "white", "borda": "black", "caixa": "black"}


def test_hex_valido_vira_cor_do_ffmpeg():
    assert cores_da_capa({"texto": "#ffffff", "borda": "#101010", "caixa": "#e24a31"}) == {
        "texto": "0xFFFFFF", "borda": "0x101010", "caixa": "0xE24A31"}


def test_valor_invalido_nao_entra_no_filtro():
    # Nada de texto livre no filtro: ":" ou "," quebrariam o drawtext (ou injetariam opção).
    c = cores_da_capa({"texto": "white:fontsize=300", "borda": "#12345", "caixa": 7})
    assert c == {"texto": "white", "borda": "black", "caixa": "black"}
