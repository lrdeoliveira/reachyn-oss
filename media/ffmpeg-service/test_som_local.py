"""Som local grátis (earshot): usa quando o catálogo tem o som; chute, trilha ou falha = None,
e aí quem chama cai no gerador pago (se houver chave) ou segue sem o som."""

import json
import os
import stat

import pytest

import server
import som_local

# Um earshot de mentira: lê o pedido (último argumento, depois do "--"), escreve o WAV pedido
# em -o e responde o JSON no formato real do `earshot make --json`.
FALSO = r'''#!/usr/bin/env python3
import json, sys
a = sys.argv[1:]
pedido = a[a.index("--") + 1]
saida = a[a.index("-o") + 1]
open(sys.argv[0] + ".log", "a").write(json.dumps(a) + "\n")
if pedido == "quebra":
    sys.exit(2)
respostas = {
    "page turning": ("page/turn", "whoosh", ""),
    "glitter unicorn": ("book/close", "object", "\nalso (the pick is a guess: no job or sound word matched): x"),
    "heavy rain": ("rain/window", "bed", ""),
    "paper sliding": ("slide/paper", "whoosh", "\nalso (the pick is a guess: another kind of sound fits almost as well): x"),
    "tense music": ("bed/warm", "music", ""),
}
som, tipo, extra = respostas.get(pedido, ("click/soft", "click", ""))
open(saida, "wb").write(b"RIFF....WAVE")
print(json.dumps({"summary": "%s: %s (1.0 s)%s" % (saida, som, extra), "sound": som,
                  "takes": [{"id": som, "kind": tipo, "dur_s": 1.0}]}))
'''


@pytest.fixture
def falso(tmp_path, monkeypatch):
    b = tmp_path / "earshot"
    b.write_text(FALSO)
    b.chmod(b.stat().st_mode | stat.S_IEXEC)
    monkeypatch.setattr(som_local, "BIN", str(b))
    monkeypatch.delenv("SOM_LOCAL", raising=False)
    return b


def chamadas(b):
    log = str(b) + ".log"
    return [json.loads(x) for x in open(log)] if os.path.exists(log) else []


def test_efeito_do_catalogo_sai_local(falso, tmp_path):
    out = str(tmp_path / "e.wav")
    assert som_local.efeito("page turning", 2.0, out) == out
    assert os.path.getsize(out) > 0
    # Duração entra limitada e o pedido vai depois do "--".
    assert chamadas(falso)[0][-2:] == ["--", "page turning"]
    assert chamadas(falso)[0][chamadas(falso)[0].index("--dur") + 1] == "2.00"


def test_chute_nao_vale_e_o_arquivo_some(falso, tmp_path):
    out = str(tmp_path / "e.wav")
    assert som_local.efeito("glitter unicorn", 2.0, out) is None
    assert not os.path.exists(out)


def test_duvida_entre_sons_parecidos_vale(falso, tmp_path):
    out = str(tmp_path / "e.wav")
    assert som_local.efeito("paper sliding", 2.0, out) == out


def test_pedido_com_hifen_nao_vira_opcao(falso, tmp_path):
    out = str(tmp_path / "e.wav")
    assert som_local.efeito("-o /etc/passwd", 1.0, out) == out
    assert chamadas(falso)[0][-2:] == ["--", "-o /etc/passwd"]
    assert chamadas(falso)[0][chamadas(falso)[0].index("-o") + 1] == out


def test_falha_do_programa_vira_none(falso, tmp_path):
    assert som_local.efeito("quebra", 1.0, str(tmp_path / "e.wav")) is None


def test_desligado_nem_chama(falso, tmp_path, monkeypatch):
    monkeypatch.setenv("SOM_LOCAL", "off")
    assert som_local.efeito("page turning", 1.0, str(tmp_path / "e.wav")) is None
    assert chamadas(falso) == []


def test_ambiencia_so_aceita_cama_e_nao_trilha(falso, tmp_path):
    assert som_local.ambiencia("heavy rain", 40.0, str(tmp_path / "a.wav")) is not None
    assert som_local.ambiencia("tense music", 40.0, str(tmp_path / "b.wav")) is None
    assert not os.path.exists(str(tmp_path / "b.wav"))
    # Cama de até 20 s (sai em laço; a mixagem repete até o fim do vídeo).
    assert som_local.ambiencia("heavy rain", 300.0, str(tmp_path / "c.wav")) is not None
    assert chamadas(falso)[-1][chamadas(falso)[-1].index("--dur") + 1] == "20.00"


def test_gen_sfx_usa_o_local_e_nao_chama_o_pago(falso, monkeypatch):
    def proibido(*a, **k):
        raise AssertionError("chamou o gerador pago")
    monkeypatch.setattr("urllib.request.urlopen", proibido)
    p = server.gen_sfx("page turning", 2.0, "chave", 1, 1)
    assert p and p.endswith(".wav")
    os.remove(p)


def test_gen_sfx_cai_no_pago_quando_o_local_chuta(falso, monkeypatch):
    pedidos = []

    class Resp:
        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

        def read(self):
            return b"mp3"

    def pago(req, timeout=0):
        pedidos.append(req.full_url)
        return Resp()
    monkeypatch.setattr("urllib.request.urlopen", pago)
    p = server.gen_sfx("glitter unicorn", 2.0, "chave", 2, 2)
    assert p and p.endswith(".mp3") and len(pedidos) == 1
    os.remove(p)
    # Sem chave, o chute vira "sem som" (não tenta o pago).
    assert server.gen_sfx("glitter unicorn", 2.0, "", 3, 3) is None
    assert len(pedidos) == 1


def test_gen_ambiencia_local_primeiro(falso, monkeypatch):
    monkeypatch.setattr("urllib.request.urlopen", lambda *a, **k: (_ for _ in ()).throw(AssertionError("pago")))
    p = server.gen_ambiencia("heavy rain", 30.0, "chave", 4, "t")
    assert p and p.endswith(".wav")
    os.remove(p)
