#!/usr/bin/env bash
# Sobe o ComfyUI numa GPU do Google Colab e abre um túnel ssh privado até ele:
#
#   sua máquina BIND:8189  ──(colab ssh --proxy-mode)──►  VM do Colab 127.0.0.1:8188
#
# Nada fica exposto na internet: o ComfyUI escuta só no loopback da VM, e o túnel só na sua máquina.
# Guia completo: docs/COMFYUI-NO-COLAB.md
#
# Uso:
#   ./scripts/comfy-colab/subir.sh               # GPU L4 (24 GB), sessão "comfy", porta local 8189
#   ./scripts/comfy-colab/subir.sh A100          # outra GPU (T4, L4, A100, H100, G4...)
#   ./scripts/comfy-colab/subir.sh L4 --sem-drive
#
# Variáveis:
#   COLAB_COMFY_PACKS    pacotes do modelos.txt a baixar (padrão: imagem; "tudo"; "nenhum")
#   COLAB_COMFY_SESSION  nome da sessão no Colab (padrão: comfy)
#   COLAB_COMFY_PORT     porta local do túnel (padrão: 8189)
#   COLAB_COMFY_BIND     endereço local do túnel (padrão: 127.0.0.1). Em Linux com o engine no
#                        Docker, use o IP do docker0 (ver o guia). Nunca 0.0.0.0.
#   COLAB_SSH_KEY        chave ssh usada no túnel (padrão: ~/.ssh/id_ed25519_colab, criada se faltar)
#   COLAB_HF_TOKEN_FILE  arquivo com token de leitura do Hugging Face (opcional)
#
# Para desligar e parar de gastar unidades: ./scripts/comfy-colab/desligar.sh
set -euo pipefail

GPU="${1:-L4}"
SESSION="${COLAB_COMFY_SESSION:-comfy}"
LOCAL_PORT="${COLAB_COMFY_PORT:-8189}"
BIND="${COLAB_COMFY_BIND:-127.0.0.1}"
PACKS="${COLAB_COMFY_PACKS:-imagem}"
MOUNT_DRIVE=true
for arg in "$@"; do
  if [ "$arg" = "--sem-drive" ]; then
    MOUNT_DRIVE=false
  fi
done

if [ "$BIND" = "0.0.0.0" ] || [ "$BIND" = "::" ]; then
  echo "COLAB_COMFY_BIND=$BIND exporia o ComfyUI para a rede inteira. Use 127.0.0.1 ou o IP do docker0." >&2
  exit 1
fi
command -v colab >/dev/null 2>&1 || { echo "Falta o comando colab: uv tool install google-colab-cli" >&2; exit 1; }

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
SSH_KEY="${COLAB_SSH_KEY:-$HOME/.ssh/id_ed25519_colab}"
if [ ! -f "$SSH_KEY" ]; then
  ssh-keygen -t ed25519 -N "" -C "colab-comfy" -f "$SSH_KEY"
fi
TUNNEL_PATTERN="${BIND}:${LOCAL_PORT}:127.0.0.1:8188"

echo "[1/4] Sessão Colab '$SESSION' (GPU=$GPU)..."
if ! colab status -s "$SESSION" >/dev/null 2>&1; then
  colab new -s "$SESSION" --gpu "$GPU"
fi
colab status -s "$SESSION"

if [ "$MOUNT_DRIVE" = true ]; then
  echo "[2/4] Montando o Google Drive em /content/drive (a 1ª vez abre a autorização no navegador)..."
  colab drivemount -s "$SESSION" || echo "[aviso] drivemount falhou: seguindo só com o disco da VM"
fi

echo "[3/4] Enviando os scripts e instalando o ComfyUI na VM..."
# O runtime aceita UMA conexão ssh por vez: um túnel antigo aberto faria o bootstrap falhar (HTTP 429).
pkill -f "$TUNNEL_PATTERN" 2>/dev/null || true
sleep 1
for f in bootstrap.sh modelos.py modelos.txt; do
  colab upload -s "$SESSION" "$SCRIPT_DIR/$f" "/content/$f"
done
# Token do Hugging Face (repositórios com licença aceita): vai como ARQUIVO, nunca na linha de
# comando, e só se existir. Crie com permissão 600.
HF_TOKEN_FILE="${COLAB_HF_TOKEN_FILE:-$HOME/.config/comfy-colab/hf-token}"
if [ -s "$HF_TOKEN_FILE" ]; then
  colab upload -s "$SESSION" "$HF_TOKEN_FILE" /content/.hf_token
fi
# shellcheck disable=SC2086
colab ssh -s "$SESSION" -i "$SSH_KEY" --force -- bash /content/bootstrap.sh $PACKS

echo "[4/4] Abrindo o túnel ${BIND}:${LOCAL_PORT} -> Colab 127.0.0.1:8188..."
# </dev/null e >/dev/null: sem isso o ssh em segundo plano segura a saída do script.
ssh -N -f \
  -i "$SSH_KEY" \
  -o StrictHostKeyChecking=no \
  -o UserKnownHostsFile=/dev/null \
  -o ExitOnForwardFailure=yes \
  -o ServerAliveInterval=20 \
  -o ProxyCommand="colab ssh --proxy-mode -i $SSH_KEY -s $SESSION" \
  -L "${BIND}:${LOCAL_PORT}:127.0.0.1:8188" \
  root@colab </dev/null >/dev/null 2>&1

sleep 2
curl --noproxy '*' -sf "http://${BIND}:${LOCAL_PORT}/system_stats" | head -c 300 && echo ""
echo ""
echo "ComfyUI no Colab ($GPU) pronto em http://${BIND}:${LOCAL_PORT}"
echo "  Download dos modelos: $SCRIPT_DIR/modelos.sh status"
echo "  Desligar (para de gastar unidades): $SCRIPT_DIR/desligar.sh"
