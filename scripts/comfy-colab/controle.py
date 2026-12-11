#!/usr/bin/env python3
"""Controle do ComfyUI no Colab: liga, desliga e informa o status para o botão ☁️ Colab do Reachyn.

Roda na máquina que tem o comando `colab` autorizado (a mesma onde você rodaria o subir.sh):

    ligar    = subir.sh     (cria a sessão de GPU, instala, baixa os modelos e abre o túnel).
               Leva minutos: roda em segundo plano e o status mostra "activating".
    desligar = desligar.sh  (fecha o túnel e ENCERRA a VM: para de gastar unidades).

Só biblioteca padrão (Python 3.9+). Fechado por padrão:
- escuta em 127.0.0.1:8191 (COMFY_CONTROL_HOST / COMFY_CONTROL_PORT). 0.0.0.0 é recusado;
- toda rota exige o cabeçalho X-Control-Token, comparado em tempo constante. O token vem de um
  arquivo (COMFY_CONTROL_TOKEN_FILE, padrão ~/.config/comfy-colab/token), com 32+ caracteres;
- o log não grava cabeçalhos nem o token.

    GET  /status  -> {"service": "active|inactive|activating|deactivating|failed|external",
                      "ready": bool, "checkpoints": [...], "gpu": "L4", "units": saldo, "units_rate": gasto/h}
    POST /start   -> liga (?gpu=G4 escolhe a placa; sem nada = COLAB_COMFY_GPU, padrão L4)
    POST /stop    -> desliga

"failed"   = a sessão existe (gastando unidades), mas o ComfyUI não responde pelo túnel. Ligar de
             novo refaz o túnel sem recriar a VM.
"external" = há uma sessão aberta fora do Reachyn (no navegador). Desligar encerra todas.

Guia: docs/COMFYUI-NO-COLAB.md, seção "Botão de ligar e desligar".
"""
import hmac
import json
import os
import re
import subprocess
import threading
import time
import urllib.parse
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import List, Tuple

AQUI = os.path.dirname(os.path.abspath(__file__))
HOST = os.environ.get("COMFY_CONTROL_HOST", "127.0.0.1")
PORT = int(os.environ.get("COMFY_CONTROL_PORT", "8191"))
# O túnel do ComfyUI que o subir.sh abre: mesmo endereço e porta que ele usa.
BIND = os.environ.get("COLAB_COMFY_BIND", "127.0.0.1")
COMFY = "http://%s:%s" % (BIND, os.environ.get("COLAB_COMFY_PORT", "8189"))
LOG = os.path.expanduser(os.environ.get("COMFY_CONTROL_LOG", "~/.config/comfy-colab/colab.log"))
SESSION = os.environ.get("COLAB_COMFY_SESSION", "comfy")
GPU = os.environ.get("COLAB_COMFY_GPU", "L4").upper()
# Placas que a tela pode pedir. A G4 é o "Turbo": bem mais memória, bem mais unidades por hora.
GPUS = tuple(g.strip().upper() for g in os.environ.get("COLAB_COMFY_GPUS", "L4,G4").split(",") if g.strip())
GPU_FILE = os.path.expanduser(os.environ.get("COMFY_CONTROL_GPU_FILE", "~/.config/comfy-colab/gpu"))
TOKEN_FILE = os.path.expanduser(os.environ.get("COMFY_CONTROL_TOKEN_FILE", "~/.config/comfy-colab/token"))
# Serviços (launchd, systemd) entregam um PATH mínimo; o `colab` costuma morar em ~/.local/bin.
ENV = dict(os.environ, PATH=os.path.expanduser("~/.local/bin") + ":/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin",
           COLAB_COMFY_SESSION=SESSION)
UP, DOWN = "subir.sh", "desligar.sh"


def load_token() -> str:
    with open(TOKEN_FILE, encoding="utf-8") as f:
        tok = f.read().strip()
    if len(tok) < 32:
        raise SystemExit("controle: token curto demais (mínimo 32 caracteres) em " + TOKEN_FILE)
    return tok


def comfy_ready() -> Tuple[bool, List[str]]:
    """O ComfyUI responde pelo túnel? Devolve também os checkpoints e UNets instalados."""
    abre = urllib.request.build_opener(urllib.request.ProxyHandler({}))
    try:
        with abre.open(COMFY + "/system_stats", timeout=4) as r:
            r.read()
    except Exception:
        return False, []
    nomes: List[str] = []
    for no, campo in (("CheckpointLoaderSimple", "ckpt_name"), ("UNETLoader", "unet_name")):
        try:
            with abre.open("%s/object_info/%s" % (COMFY, no), timeout=4) as r:
                nomes += [n for n in json.load(r)[no]["input"]["required"][campo][0] if isinstance(n, str)]
        except Exception:
            pass
    return True, sorted(set(nomes))


def rodando(script: str) -> bool:
    """O script está em execução? Ancorado no começo da linha de comando ("bash …/script"): um
    `pgrep -f script` solto casaria com qualquer processo que só CITE o nome (um editor, um cp)."""
    padrao = r"^(/bin/)?bash [^ ]*" + script.replace(".", r"\.")
    return subprocess.run(["pgrep", "-f", padrao], capture_output=True, env=ENV).returncode == 0


_sessao = {"quando": 0.0, "viva": False, "outras": []}


def _le_sessoes(forcar: bool = False) -> None:
    """`colab sessions` leva alguns segundos: a thread de fundo relê a cada 20 s e o /status usa o
    que está guardado. Guarda também as OUTRAS sessões (abertas no navegador): gastam unidades e
    ocupam a cota de GPU, então a tela mostra e pode desligar."""
    if not forcar and _sessao["quando"] > 0:
        return
    try:
        out = subprocess.run(["colab", "sessions"], capture_output=True, text=True, timeout=25,
                             env=ENV, stdin=subprocess.DEVNULL).stdout
        outras = [m.group(1) for linha in out.splitlines()
                  if linha.strip().startswith("[") and "[%s]" % SESSION not in linha
                  for m in [re.search(r"Hardware:\s*([A-Za-z0-9]+)", linha)] if m]
        _sessao.update(viva="[%s]" % SESSION in out, outras=outras)
    except Exception:
        pass
    _sessao["quando"] = time.time()


def sessao_viva() -> bool:
    _le_sessoes()
    return bool(_sessao["viva"])


def sessoes_de_fora() -> List[str]:
    _le_sessoes()
    return list(_sessao["outras"])


_uso = {"quando": 0.0, "dados": {}}


def unidades(forcar: bool = False) -> dict:
    """Saldo e gasto por hora (`colab usage`), relidos a cada 60 s pela thread de fundo."""
    if not forcar and _uso["quando"] > 0:
        return _uso["dados"]
    dados = _uso["dados"]
    try:
        out = subprocess.run(["colab", "usage"], capture_output=True, text=True, timeout=25,
                             env=ENV, stdin=subprocess.DEVNULL).stdout
        saldo = re.search(r"balance:\s*([\d.,]+)", out)
        taxa = re.search(r"rate:\s*([\d.,]+)", out)
        if saldo:
            dados = {"units": float(saldo.group(1).replace(",", "")),
                     "units_rate": float(taxa.group(1).replace(",", "")) if taxa else 0.0}
    except Exception:
        pass
    _uso.update(quando=time.time(), dados=dados)
    return dados


def gpu_atual() -> str:
    try:
        with open(GPU_FILE, encoding="utf-8") as f:
            g = f.read().strip().upper()
        return g if g in GPUS else GPU
    except OSError:
        return GPU


def status() -> dict:
    if rodando(DOWN):
        return {"service": "deactivating", "ready": False, "checkpoints": []}
    ready, ckpts = comfy_ready()
    if ready:
        return {"service": "active", "ready": True, "checkpoints": ckpts, "gpu": gpu_atual()}
    if rodando(UP):
        return {"service": "activating", "ready": False, "checkpoints": [], "gpu": gpu_atual()}
    if sessao_viva():
        return {"service": "failed", "ready": False, "checkpoints": [], "gpu": gpu_atual()}
    fora = sessoes_de_fora()
    if fora:
        return {"service": "external", "ready": False, "checkpoints": [], "gpu": fora[0]}
    return {"service": "inactive", "ready": False, "checkpoints": []}


def dispara(script: str, *args: str) -> Tuple[bool, str]:
    caminho = os.path.join(AQUI, script)
    if not os.path.isfile(caminho):
        return False, "script não encontrado: " + script
    os.makedirs(os.path.dirname(LOG), exist_ok=True)
    with open(LOG, "ab") as log:
        log.write(("\n[%s] %s %s\n" % (time.strftime("%F %T"), script, " ".join(args))).encode())
        log.flush()
        subprocess.Popen(["/bin/bash", caminho, *args], stdin=subprocess.DEVNULL, stdout=log,
                         stderr=subprocess.STDOUT, start_new_session=True, env=ENV)
    _sessao["quando"] = 0.0
    time.sleep(1)  # o status devolvido já enxerga o script rodando
    return True, ""


def start(pedida: str = "") -> Tuple[bool, str]:
    pedida = pedida.upper() if pedida.upper() in GPUS else ""
    trocar = bool(pedida) and pedida != gpu_atual() and sessao_viva()
    if rodando(UP) or (comfy_ready()[0] and not trocar):
        return True, ""
    if rodando(DOWN):
        return False, "ainda desligando; tente de novo em alguns segundos"
    gpu = pedida or GPU
    if sessao_viva():
        if trocar:
            # Troca de placa (ex.: L4 ligada -> G4): encerra a sessão e cria outra na placa pedida.
            # O subir.sh sozinho reaproveitaria a VM que já existe.
            subprocess.run(["/bin/bash", os.path.join(AQUI, DOWN)], capture_output=True, timeout=180,
                           env=ENV, stdin=subprocess.DEVNULL)
            _sessao["quando"] = 0.0
        else:
            gpu = gpu_atual()  # sessão viva com o ComfyUI caído: religa na placa em que já está
    os.makedirs(os.path.dirname(GPU_FILE), exist_ok=True)
    with open(GPU_FILE, "w", encoding="utf-8") as f:
        f.write(gpu)
    return dispara(UP, gpu)


def stop() -> Tuple[bool, str]:
    if rodando(DOWN):
        return True, ""
    subprocess.run(["pkill", "-TERM", "-f", r"^(/bin/)?bash [^ ]*subir\.sh"], capture_output=True, env=ENV)
    if sessoes_de_fora() and not sessao_viva():
        return dispara(DOWN, "--todas")
    return dispara(DOWN)


class Handler(BaseHTTPRequestHandler):
    server_version = "comfy-colab-control"
    sys_version = ""
    token = ""

    def _send(self, code: int, body: dict) -> None:
        raw = json.dumps(body).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def _authorized(self) -> bool:
        got = self.headers.get("X-Control-Token", "")
        return hmac.compare_digest(got.encode(), self.token.encode())

    def do_GET(self) -> None:
        if not self._authorized():
            return self._send(403, {"error": "forbidden"})
        if self.path != "/status":
            return self._send(404, {"error": "not found"})
        self._send(200, {**status(), **unidades()})

    def do_POST(self) -> None:
        if not self._authorized():
            return self._send(403, {"error": "forbidden"})
        url = urllib.parse.urlsplit(self.path)
        if url.path == "/start":
            ok, detalhe = start(urllib.parse.parse_qs(url.query).get("gpu", [""])[0])
        elif url.path == "/stop":
            ok, detalhe = stop()
        else:
            return self._send(404, {"error": "not found"})
        if not ok:
            return self._send(500, {"error": "o comando do Colab falhou", "detail": detalhe[:300]})
        self._send(200, {"ok": True, **status(), **unidades()})

    def log_message(self, fmt: str, *args) -> None:  # sem cabeçalhos nem token no log
        print("%s %s" % (self.address_string(), fmt % args), flush=True)


def _atualiza_em_fundo() -> None:
    n = 0
    while True:
        _le_sessoes(forcar=True)
        if n % 3 == 0:
            unidades(forcar=True)
        n += 1
        time.sleep(20)


def main() -> None:
    if HOST in ("0.0.0.0", "::", ""):
        raise SystemExit("controle: COMFY_CONTROL_HOST=%r abriria o controle para a rede inteira. "
                         "Use 127.0.0.1 ou o IP do docker0." % HOST)
    Handler.token = load_token()
    _le_sessoes(forcar=True)  # primeira leitura antes de abrir a porta: nada de status vazio
    unidades(forcar=True)
    threading.Thread(target=_atualiza_em_fundo, daemon=True).start()
    print("controle do Colab em http://%s:%d" % (HOST, PORT), flush=True)
    ThreadingHTTPServer((HOST, PORT), Handler).serve_forever()


if __name__ == "__main__":
    main()
