#!/usr/bin/env bash
# Fecha o túnel ssh e encerra a VM de GPU no Colab, para não gastar unidades com ela parada.
#   ./scripts/comfy-colab/desligar.sh          # só a sessão do ComfyUI
#   ./scripts/comfy-colab/desligar.sh --todas  # também as sessões abertas pelo navegador
set -euo pipefail

SESSION="${COLAB_COMFY_SESSION:-comfy}"
LOCAL_PORT="${COLAB_COMFY_PORT:-8189}"
BIND="${COLAB_COMFY_BIND:-127.0.0.1}"

pkill -f "${BIND}:${LOCAL_PORT}:127.0.0.1:8188" 2>/dev/null || true
if [ "${1:-}" = "--todas" ]; then
  colab stop --all || true
else
  colab stop -s "$SESSION" || true
fi
echo "Sessão Colab '$SESSION' encerrada e túnel ${BIND}:${LOCAL_PORT} fechado."
