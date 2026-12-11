#!/usr/bin/env bash
# Modelos do ComfyUI no Colab (sessão já no ar pelo subir.sh).
#
#   ./scripts/comfy-colab/modelos.sh status              # andamento do download e espaço em disco
#   ./scripts/comfy-colab/modelos.sh buscar flux         # nomes que o índice do ComfyUI sabe baixar
#   ./scripts/comfy-colab/modelos.sh nome <arquivo>...   # baixa arquivo(s) avulso(s) do índice
#   ./scripts/comfy-colab/modelos.sh imagem video        # baixa pacotes do modelos.txt ("tudo" = todos)
#
# Usa `colab exec` (não ssh), então funciona com o túnel aberto. Não rode dois ao mesmo tempo na
# mesma sessão: o núcleo executa um comando por vez e o segundo fica preso na fila.
set -euo pipefail

SESSION="${COLAB_COMFY_SESSION:-comfy}"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
[ $# -ge 1 ] || { sed -n '2,10p' "$0"; exit 1; }

remoto() { printf '%s\n' "$1" | colab exec -s "$SESSION"; }
ARGS_JSON="$(python3 -c 'import json,sys; print(json.dumps(sys.argv[1:]))' "$@")"

case "$1" in
  status)
    remoto 'import subprocess
print(subprocess.run("""tail -n 45 /content/models.log 2>/dev/null; echo; pgrep -f "[m]odelos.py" >/dev/null && echo "[download EM ANDAMENTO]" || echo "[download parado]"; du -sh /content/ComfyUI/models | tail -1; df -h /content | tail -1""", shell=True, capture_output=True, text=True, stdin=subprocess.DEVNULL).stdout)'
    ;;
  buscar)
    colab upload -s "$SESSION" "$SCRIPT_DIR/modelos.py" /content/modelos.py >/dev/null
    remoto "import subprocess, json
a = json.loads(r'''$ARGS_JSON''')
print(subprocess.run(['python3', '/content/modelos.py', '--buscar', *a[1:2]], capture_output=True, text=True).stdout)"
    ;;
  *)
    for f in modelos.py modelos.txt; do
      colab upload -s "$SESSION" "$SCRIPT_DIR/$f" "/content/$f" >/dev/null
    done
    # Com o Drive montado, o download vai para MyDrive/ComfyUI/models (COLAB_COMFY_SAVE_DRIVE=0 desliga).
    remoto "import subprocess, json, os
a = json.loads(r'''$ARGS_JSON''')
if a[0] == 'nome':
    a = ['--nome', *a[1:]]
env = dict(os.environ)
env['COMFY_MODELS_SAVE_DRIVE'] = '1' if os.path.isdir('/content/drive/MyDrive') and '${COLAB_COMFY_SAVE_DRIVE:-1}' == '1' else '0'
subprocess.Popen(['python3', '/content/modelos.py', *a], stdout=open('/content/models.log', 'a'), stderr=subprocess.STDOUT, start_new_session=True, env=env)
print('download iniciado em segundo plano:', a)"
    echo "Acompanhe com: $0 status"
    ;;
esac
