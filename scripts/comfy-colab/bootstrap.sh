#!/usr/bin/env bash
# Instala e sobe o ComfyUI dentro da VM de GPU do Google Colab. Roda NA VM: chamado pelo subir.sh
# (via `colab ssh`) ou pela célula do notebook descrita em docs/COMFYUI-NO-COLAB.md.
# Com o Google Drive montado, output/input/user ficam em MyDrive/ComfyUI e os modelos já guardados
# em MyDrive/ComfyUI/models são usados de lá; o resto é baixado pelo modelos.py.
# Uso: bash bootstrap.sh [pacotes de modelos...]   (ex.: imagem | imagem video | tudo | nenhum)
set -euo pipefail

PACKS="${*:-imagem}"
RESTART=0
COMFY_DIR="/content/ComfyUI"
DRIVE_ROOT="/content/drive/MyDrive/ComfyUI"

if ! command -v uv >/dev/null 2>&1; then
  curl -LsSf https://astral.sh/uv/install.sh | sh
  export PATH="$HOME/.local/bin:$PATH"
fi

if [ ! -d "$COMFY_DIR/.git" ]; then
  git clone --depth 1 https://github.com/comfyanonymous/ComfyUI.git "$COMFY_DIR"
fi

cd "$COMFY_DIR"

# Link persistent Drive folders when Google Drive is mounted
if [ -d "/content/drive/MyDrive" ]; then
  mkdir -p "$DRIVE_ROOT/output" "$DRIVE_ROOT/input" "$DRIVE_ROOT/user"
  for sub in output input user; do
    if [ -d "$COMFY_DIR/$sub" ] && [ ! -L "$COMFY_DIR/$sub" ]; then
      cp -rn "$COMFY_DIR/$sub/." "$DRIVE_ROOT/$sub/" 2>/dev/null || true
      rm -rf "$COMFY_DIR/$sub"
      RESTART=1
    fi
    ln -sfn "$DRIVE_ROOT/$sub" "$COMFY_DIR/$sub"
  done
  # Scripts no Drive: o mesmo ambiente sobe pela página do Colab, sem terminal.
  mkdir -p "$DRIVE_ROOT/colab"
  for f in bootstrap.sh modelos.py modelos.txt; do
    if [ -f "/content/$f" ] && [ "$(readlink -f "/content/$f")" != "$(readlink -f "$DRIVE_ROOT/colab/$f")" ]; then
      cp -f "/content/$f" "$DRIVE_ROOT/colab/$f"
    fi
  done
  # Modelos que JÁ estão no Drive (MyDrive/ComfyUI/models) entram como pasta extra de busca:
  # aparecem no ComfyUI sem baixar de novo, e o modelos.py pula o que já existe lá.
  # Cada tipo de modelo do ComfyUI ganha sua pasta no Drive JÁ AGORA: a lista abaixo só é lida
  # quando o ComfyUI sobe, e um modelo movido para uma pasta que não está nela sumiria da tela
  # até a próxima sessão.
  mkdir -p "$DRIVE_ROOT/models"
  for d in "$COMFY_DIR/models"/*/; do
    [ -d "$d" ] && mkdir -p "$DRIVE_ROOT/models/$(basename "$d")"
  done
  if [ -d "$DRIVE_ROOT/models" ]; then
    {
      echo "drive:"
      echo "  base_path: $DRIVE_ROOT/models"
      for d in "$DRIVE_ROOT/models"/*/; do
        n=$(basename "$d")
        case "$n" in
          clip|unet) ;;  # nomes antigos: entram abaixo, junto com os atuais
          text_encoders) printf '  text_encoders: |\n    text_encoders\n    clip\n' ;;
          diffusion_models) printf '  diffusion_models: |\n    diffusion_models\n    unet\n' ;;
          *) echo "  $n: $n" ;;
        esac
      done
    } > /tmp/extra_model_paths.yaml
    if ! cmp -s /tmp/extra_model_paths.yaml "$COMFY_DIR/extra_model_paths.yaml"; then
      cp /tmp/extra_model_paths.yaml "$COMFY_DIR/extra_model_paths.yaml"
      RESTART=1
    fi
  fi
  echo "[colab-comfy] Google Drive linked -> $DRIVE_ROOT"
fi

# Install ComfyUI deps into Colab's system Python (which already has CUDA PyTorch!)
uv pip install --system -q -r requirements.txt

# Essential custom nodes (idempotent)
mkdir -p "$COMFY_DIR/custom_nodes"
for repo in \
  "https://github.com/ltdrdata/ComfyUI-Manager.git" \
  "https://github.com/Kosinkadink/ComfyUI-VideoHelperSuite.git" \
  "https://github.com/kijai/ComfyUI-KJNodes.git" \
  "https://github.com/city96/ComfyUI-GGUF.git"
do
  name=$(basename "$repo" .git)
  if [ ! -d "$COMFY_DIR/custom_nodes/$name" ]; then
    git clone --depth 1 "$repo" "$COMFY_DIR/custom_nodes/$name"
    RESTART=1  # nó novo só aparece depois de reiniciar o ComfyUI
    if [ -f "$COMFY_DIR/custom_nodes/$name/requirements.txt" ]; then
      uv pip install --system -q -r "$COMFY_DIR/custom_nodes/$name/requirements.txt" || true
    fi
  fi
done

# O download roda em segundo plano na VM; acompanhe com: ./scripts/comfy-colab/modelos.sh status
if [ "$PACKS" != "nenhum" ] && [ -f /content/modelos.py ]; then
  if pgrep -f "modelos.py" >/dev/null 2>&1; then
    echo "[colab-comfy] download de modelos já em andamento"
  else
    # shellcheck disable=SC2086
    # Com o Drive montado, cada modelo baixado é movido para MyDrive/ComfyUI/models (não baixa de
    # novo na próxima sessão). COLAB_COMFY_SAVE_DRIVE=0 mantém só no disco da VM.
    SAVE_DRIVE=0
    if [ -d "/content/drive/MyDrive" ] && [ "${COLAB_COMFY_SAVE_DRIVE:-1}" = 1 ]; then SAVE_DRIVE=1; fi
    # Token do Hugging Face enviado pelo subir.sh (repositórios com licença aceita).
    HF_TOKEN_ARQ=""
    if [ -s /content/.hf_token ]; then chmod 600 /content/.hf_token; HF_TOKEN_ARQ=$(tr -d '[:space:]' < /content/.hf_token); fi
    HF_TOKEN=$HF_TOKEN_ARQ COMFY_MODELS_SAVE_DRIVE=$SAVE_DRIVE nohup python3 /content/modelos.py $PACKS >> /content/models.log 2>&1 &
    echo "[colab-comfy] baixando modelos ($PACKS) em segundo plano -> /content/models.log"
  fi
fi

# ComfyUI escuta SÓ no loopback da VM (127.0.0.1:8188): o acesso é pelo túnel ssh ou pela janela do Colab.
# If output/input/user were just moved to Drive (a running ComfyUI still holds the old folders) or a
# custom node was just installed, restart it.
if [ "$RESTART" = 1 ]; then
  pkill -f "ComfyUI/main.py" 2>/dev/null || true
  sleep 2
fi
if pgrep -f "ComfyUI/main.py" >/dev/null 2>&1; then
  echo "[colab-comfy] ComfyUI already running on 127.0.0.1:8188"
else
  nohup python3 "$COMFY_DIR/main.py" --listen 127.0.0.1 --port 8188 > /content/comfyui.log 2>&1 &
  for _ in $(seq 1 90); do
    if curl -sf http://127.0.0.1:8188/system_stats >/dev/null 2>&1; then
      echo "[colab-comfy] ComfyUI READY on 127.0.0.1:8188"
      exit 0
    fi
    sleep 1
  done
  echo "[colab-comfy] Timed out waiting for ComfyUI; last log lines:"
  tail -n 30 /content/comfyui.log || true
  exit 1
fi
