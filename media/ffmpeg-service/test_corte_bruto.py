"""Testes do corte bruto (corte_bruto.py)."""

import pytest

import corte_bruto as cb


def test_valida_e_limita_ao_fim_do_video():
    assert cb.validar_trechos([[0, 1.5], [2.0, 9.0]], duracao=8.0) == [(0.0, 1.5), (2.0, 8.0)]


@pytest.mark.parametrize("ruim", [[], [[2, 1]], [[0, 2], [1, 3]], [[0]], "x", [[-1, 2]]])
def test_recusa_trechos_ruins(ruim):
    with pytest.raises(ValueError):
        cb.validar_trechos(ruim, duracao=10.0)


def test_recusa_trechos_demais():
    with pytest.raises(ValueError):
        cb.validar_trechos([[i, i + 0.5] for i in range(cb.MAX_TRECHOS + 1)], duracao=1000.0)


def test_filtro_corta_cada_trecho_e_concatena_com_audio():
    f = cb.filtro([(0.0, 1.5), (2.0, 4.0)])
    assert "[0:v]trim=start=0.000:end=1.500,setpts=PTS-STARTPTS[v0]" in f
    assert "atrim=start=2.000:end=4.000" in f
    assert "afade=t=out:st=1.990" in f
    assert f.endswith("[v0][a0][v1][a1]concat=n=2:v=1:a=1[v][a]")


def test_filtro_sem_audio():
    f = cb.filtro([(0.0, 1.0)], com_audio=False)
    assert "atrim" not in f
    assert f.endswith("[v0]concat=n=1:v=1:a=0[v]")
