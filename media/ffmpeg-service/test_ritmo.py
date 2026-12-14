"""Testes dos cortes no ritmo (ritmo.py)."""

import ritmo


def _batidas(periodo_s, fase_s, dur_s, hop_s=ritmo.QUADRO / ritmo.TAXA):
    n = int(dur_s / hop_s)
    env = [0.0] * n
    t = fase_s
    while t < dur_s:
        env[int(round(t / hop_s))] = 1.0
        t += periodo_s
    return env


def test_desloca_o_corte_para_as_trocas_cairem_nas_batidas():
    hop = ritmo.QUADRO / ritmo.TAXA
    env = _batidas(0.5, 0.25, 60.0)          # batidas em 0,25 / 0,75 / 1,25 ...
    cortes = [2.0, 4.0, 6.0, 8.0]             # trocas de cena no vídeo
    o = ritmo.melhor_inicio(env, hop, cortes, inicio_padrao=30.0)
    assert 29.0 <= o <= 30.0
    # Com o início escolhido, cada troca cai a até 1 quadro de uma batida.
    for c in cortes:
        assert ritmo._forca(env, o + c, hop) == 1.0


def test_ja_alinhado_ou_sem_ganho_fica_o_padrao():
    hop = ritmo.QUADRO / ritmo.TAXA
    env = _batidas(0.5, 0.0, 60.0)
    assert ritmo.melhor_inicio(env, hop, [2.0, 4.0, 6.0], inicio_padrao=30.0) == 30.0
    plano = [0.0] * 2000
    assert ritmo.melhor_inicio(plano, hop, [2.0, 4.0], inicio_padrao=30.0) == 30.0


def test_poucos_cortes_ou_sem_folga_nao_mexe():
    hop = ritmo.QUADRO / ritmo.TAXA
    env = _batidas(0.5, 0.25, 60.0)
    assert ritmo.melhor_inicio(env, hop, [2.0], inicio_padrao=30.0) == 30.0
    assert ritmo.melhor_inicio(env, hop, [2.0, 4.0], inicio_padrao=0.0) == 0.0


def test_envelope_acha_o_ataque():
    amostras = [0.0] * (ritmo.QUADRO * 40)
    for k in range(ritmo.QUADRO * 20, ritmo.QUADRO * 21):
        amostras[k] = 0.8
    env = ritmo.envelope_de_ataques(amostras)
    assert env.index(max(env)) == 20
