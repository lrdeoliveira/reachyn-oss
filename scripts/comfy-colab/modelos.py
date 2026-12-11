#!/usr/bin/env python3
"""Baixa os modelos do ComfyUI dentro da VM do Colab (roda na VM, não na sua máquina).

    python3 modelos.py tudo                 # todos os pacotes do modelos.txt
    python3 modelos.py imagem video         # só esses pacotes
    python3 modelos.py --buscar flux        # nomes do índice que contêm "flux"
    python3 modelos.py --nome flux1-dev.safetensors   # baixa um arquivo avulso do índice

O índice nome -> (pasta, link) sai dos modelos de fluxo que vêm com o ComfyUI
(pacotes comfyui_workflow_templates*). Arquivo já baixado, ou que já está no Drive, é pulado;
download interrompido continua. Com COMFY_MODELS_SAVE_DRIVE=1 cada download é movido para o Drive
(persiste entre sessões, gasta a cota do Drive); --mover-para-drive leva o que já está na VM.
Token do Hugging Face para repositório fechado: variável HF_TOKEN.
"""
import glob
import json
import os
import shutil
import subprocess
import sys
import sysconfig
import threading
import time
from concurrent.futures import ThreadPoolExecutor

AQUI = os.path.dirname(os.path.abspath(__file__))
MODELS = os.environ.get("COMFY_MODELS_DIR", "/content/ComfyUI/models")
LISTA = os.environ.get("COMFY_MODELS_LIST", os.path.join(AQUI, "modelos.txt"))
# Modelos guardados no Drive: o ComfyUI os enxerga pela pasta extra (extra_model_paths.yaml do
# bootstrap), então não são baixados de novo. Pastas de nome antigo contam como as atuais.
DRIVE = os.environ.get("COMFY_MODELS_DRIVE", "/content/drive/MyDrive/ComfyUI/models")
ANTIGAS = {"text_encoders": "clip", "diffusion_models": "unet"}
PARALELO = int(os.environ.get("COMFY_MODELS_PARALLEL", "3"))
# COMFY_MODELS_SAVE_DRIVE=1: cada arquivo baixado é MOVIDO para o Drive (não baixa de novo nas
# próximas sessões). O download continua indo primeiro para o disco da VM: o aria2c escreve em
# vários pontos do arquivo ao mesmo tempo, o que a pasta do Drive não aguenta bem.
SALVAR_DRIVE = os.environ.get("COMFY_MODELS_SAVE_DRIVE", "") == "1"
TRAVA_DRIVE = threading.Lock()


def pastas_do_drive_no_comfy():
    """Pastas de MyDrive/ComfyUI/models que o ComfyUI em execução enxerga: as que o bootstrap
    escreveu no extra_model_paths.yaml (lido só quando o ComfyUI sobe)."""
    yaml = os.path.join(os.path.dirname(MODELS), "extra_model_paths.yaml")
    pastas = set()
    try:
        with open(yaml) as f:
            for linha in f:
                partes = linha.strip().split(":")
                valor = partes[-1].strip()
                if valor and valor != "|" and not linha.strip().startswith(("drive", "base_path")):
                    pastas.add(valor)
    except OSError:
        pass
    return pastas


def para_drive(origem, pasta, nome):
    """Move um arquivo do disco da VM para MyDrive/ComfyUI/models/<pasta>. Um por vez: o Drive
    guarda o arquivo num cache no MESMO disco até terminar de enviar, então antes de copiar
    espera haver espaço para o arquivo inteiro mais 5 GB de folga."""
    destino_dir = os.path.join(DRIVE, pasta)
    destino = os.path.join(destino_dir, nome)
    tam = os.path.getsize(origem)
    with TRAVA_DRIVE:
        os.makedirs(destino_dir, exist_ok=True)
        if os.path.exists(destino) and os.path.getsize(destino) == tam:
            if pasta.split(os.sep)[0] not in pastas_do_drive_no_comfy():
                return "já estava no Drive; cópia da VM mantida (pasta nova para o ComfyUI)"
            os.remove(origem)
            return "já estava no Drive (cópia da VM apagada)"
        for _ in range(240):  # até 2 h esperando o Drive esvaziar o cache
            if shutil.disk_usage("/").free > tam + 5e9:
                break
            time.sleep(30)
        else:
            return "FICOU NA VM: sem espaço para o cache do Drive"
        parte = destino + ".parte"
        try:
            shutil.copyfile(origem, parte)
            if os.path.getsize(parte) != tam:
                raise OSError("tamanho diferente depois da cópia")
            os.replace(parte, destino)
        except OSError as e:
            if os.path.exists(parte):
                os.remove(parte)
            return "FICOU NA VM: o Drive recusou (%s)" % e
        if pasta.split(os.sep)[0] not in pastas_do_drive_no_comfy():
            return "copiado para o Drive; cópia da VM mantida (pasta nova, o ComfyUI só a vê na próxima sessão)"
        os.remove(origem)
        return "movido para o Drive"


def mover_tudo():
    """--mover-para-drive: leva para o Drive tudo que está em models/ no disco da VM."""
    arquivos = []
    for raiz, _, nomes in os.walk(MODELS):
        for n in nomes:
            c = os.path.join(raiz, n)
            if not os.path.islink(c) and os.path.getsize(c) > 1_000_000 and not n.endswith(".aria2") \
                    and not os.path.exists(c + ".aria2"):
                arquivos.append((os.path.getsize(c), c))
    print("[drive] %d arquivo(s), %.1f GB para mover" % (len(arquivos), sum(t for t, _ in arquivos) / 1e9), flush=True)
    ruins = 0
    for tam, c in sorted(arquivos):
        pasta = os.path.relpath(os.path.dirname(c), MODELS)
        estado = para_drive(c, pasta, os.path.basename(c))
        ruins += estado.startswith("FICOU")
        print("[drive] %-62s %6.1f GB  %s" % (os.path.basename(c), tam / 1e9, estado), flush=True)
    print("[drive] FIM: %d ficaram na VM, %.0f GB livres no disco" % (ruins, shutil.disk_usage("/").free / 1e9), flush=True)
    return 1 if ruins else 0


def indice():
    idx = {}

    def anda(o):
        if isinstance(o, dict):
            if isinstance(o.get("url"), str) and isinstance(o.get("name"), str) and isinstance(o.get("directory"), str):
                idx.setdefault(o["name"], (o["directory"], o["url"]))
            for v in o.values():
                anda(v)
        elif isinstance(o, list):
            for v in o:
                anda(v)

    base = sysconfig.get_paths()["purelib"]
    for raiz in glob.glob(os.path.join(base, "comfyui_workflow_templates*")):
        for arq in glob.glob(os.path.join(raiz, "**", "*.json"), recursive=True):
            try:
                with open(arq, encoding="utf-8") as f:
                    anda(json.load(f))
            except Exception:
                pass
    return idx


def le_lista(pacotes):
    itens = []
    with open(LISTA, encoding="utf-8") as f:
        for linha in f:
            p = linha.split("#")[0].split()
            if len(p) not in (2, 4):
                continue
            if "tudo" in pacotes or p[0] in pacotes:
                itens.append((p[1], p[2] if len(p) == 4 else None, p[3] if len(p) == 4 else None))
    return itens


def baixa(item):
    nome, pasta, link = item
    destino_dir = os.path.join(MODELS, pasta)
    destino = os.path.join(destino_dir, nome)
    for sub in (pasta, ANTIGAS.get(pasta)):
        no_drive = os.path.join(DRIVE, sub, nome) if sub else ""
        if no_drive and os.path.realpath(no_drive) != os.path.realpath(destino) and os.path.exists(no_drive):
            return nome, "já está no Drive", 0
    os.makedirs(destino_dir, exist_ok=True)
    if os.path.exists(destino) and not os.path.exists(destino + ".aria2"):
        tam = os.path.getsize(destino)
        if SALVAR_DRIVE and os.path.isdir(os.path.dirname(DRIVE)):
            return nome, "já estava; " + para_drive(destino, pasta, nome), tam
        return nome, "já estava", tam
    cmd = ["aria2c", "-q", "-c", "-x", "8", "-s", "8", "-k", "8M", "--file-allocation=none",
           "--max-tries=5", "--retry-wait=5", "-d", destino_dir, "-o", nome]
    if os.environ.get("HF_TOKEN") and "huggingface.co" in link:
        cmd.append("--header=Authorization: Bearer " + os.environ["HF_TOKEN"])
    r = subprocess.run(cmd + [link], capture_output=True, text=True)
    if r.returncode != 0 or not os.path.exists(destino):
        for sobra in (destino, destino + ".aria2"):
            # arquivo de erro (página HTML de 401/404) não pode ficar com cara de modelo
            if os.path.exists(sobra) and os.path.getsize(sobra) < 1_000_000:
                os.remove(sobra)
        return nome, "FALHOU (%s) %s" % (r.returncode, link), 0
    tam = os.path.getsize(destino)
    if SALVAR_DRIVE and os.path.isdir(os.path.dirname(DRIVE)):
        return nome, "baixado; " + para_drive(destino, pasta, nome), tam
    return nome, "baixado", tam


def main():
    args = sys.argv[1:]
    idx = indice()
    if args[:1] == ["--buscar"]:
        trecho = (args[1] if len(args) > 1 else "").lower()
        for nome in sorted(idx):
            if trecho in nome.lower():
                print("%-70s %s" % (nome, idx[nome][0]))
        return 0
    if args[:1] == ["--mover-para-drive"]:
        return mover_tudo()
    if args[:1] == ["--nome"]:
        itens = [(n, None, None) for n in args[1:]]
    else:
        itens = le_lista(args or ["tudo"])
    if not shutil.which("aria2c"):
        subprocess.run("apt-get install -y -qq aria2 >/dev/null 2>&1", shell=True)

    fila, sem_link = [], []
    for nome, pasta, link in itens:
        if link is None:
            if nome not in idx:
                sem_link.append(nome)
                continue
            pasta, link = idx[nome]
        fila.append((nome, pasta, link))

    print("[modelos] %d arquivo(s) na fila, %d em paralelo" % (len(fila), PARALELO), flush=True)
    total, falhas = 0, []
    with ThreadPoolExecutor(PARALELO) as ex:
        for nome, estado, tam in ex.map(baixa, fila):
            total += tam
            if estado.startswith("FALHOU") or "FICOU NA VM" in estado:
                falhas.append(nome)
            print("[modelos] %-62s %6.1f GB  %s" % (nome, tam / 1e9, estado), flush=True)
    for nome in sem_link:
        print("[modelos] %-62s SEM LINK no índice: ponha pasta e link no modelos.txt" % nome, flush=True)
    livre = shutil.disk_usage(MODELS).free / 1e9
    print("[modelos] FIM: %.1f GB em disco, %d falha(s), %d sem link, %.0f GB livres"
          % (total / 1e9, len(falhas), len(sem_link), livre), flush=True)
    return 1 if (falhas or sem_link) else 0


if __name__ == "__main__":
    sys.exit(main())
