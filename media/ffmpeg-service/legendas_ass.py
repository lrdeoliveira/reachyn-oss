"""Legendas dinâmicas word-level em ASS nativo para o ffmpeg-service.

Inspirado na lógica de agrupamento por limite de palavras + limiar de pausa
(words_per_line / gap_threshold), portado para ASS/libass (sem MoviePy e sem
Remotion) para burn-in rápido direto no FFmpeg com destaque da palavra ativa.
"""

from __future__ import annotations

import re

PRESETS = {
    "vox_editorial": {
        "font": "Liberation Sans",
        "size_ratio": 0.046,
        "color": "#FFFFFF",
        "accent_color": "#FFD43B",
        "border_color": "#111111",
        "border": 4,
        "shadow": 2,
        "pos": "bottom",
        "uppercase": False,
        "words_per_line": 4,
        "gap_threshold": 0.75,
    },
    "reels_impacto": {
        "font": "DejaVu Sans",
        "size_ratio": 0.056,
        "color": "#FFFFFF",
        "accent_color": "#FFE600",
        "border_color": "#000000",
        "border": 5,
        "shadow": 2,
        "pos": "bottom",
        "uppercase": True,
        "words_per_line": 3,
        "gap_threshold": 0.65,
    },
    "minimal": {
        "font": "Noto Sans",
        "size_ratio": 0.040,
        "color": "#F8FAFC",
        "accent_color": "#38BDF8",
        "border_color": "#0F172A",
        "border": 2,
        "shadow": 1,
        "pos": "bottom",
        "uppercase": False,
        "words_per_line": 5,
        "gap_threshold": 0.85,
    },
}

FONTS = {
    "sans": "Liberation Sans",
    "serif": "Liberation Serif",
    "mono": "Liberation Mono",
    "dejavu": "DejaVu Sans",
    "dejavu-serif": "DejaVu Serif",
    "noto": "Noto Sans",
}


def hex_to_ass_bgr(hex_color: str | None, fallback: str = "&H00FFFFFF", alpha: int = 0) -> str:
    """Converte #RRGGBB para o formato ASS &HAABBGGRR."""
    try:
        h = str(hex_color or "").strip().lstrip("#")
        if not re.fullmatch(r"[0-9A-Fa-f]{6}", h):
            return fallback
        r, g, b = int(h[0:2], 16), int(h[2:4], 16), int(h[4:6], 16)
        a = max(0, min(255, int(alpha)))
        return f"&H{a:02X}{b:02X}{g:02X}{r:02X}"
    except Exception:
        return fallback


def escape_ass_text(text: str) -> str:
    """Escapa caracteres especiais do formato ASS para evitar injeção de tags."""
    s = str(text or "")
    s = s.replace("\\", "\\\\")
    s = s.replace("{", "(").replace("}", ")")
    s = re.sub(r"[\r\n]+", " ", s)
    return s.strip()


def format_ass_time(seconds: float) -> str:
    """Formata segundos em H:MM:SS.cc (centésimos), exigido pelo ASS."""
    s = max(0.0, float(seconds))
    cs_total = int(round(s * 100))
    cs = cs_total % 100
    sec_total = cs_total // 100
    sec = sec_total % 60
    min_total = sec_total // 60
    mins = min_total % 60
    hrs = min_total // 60
    return f"{hrs}:{mins:02d}:{sec:02d}.{cs:02d}"


def normalize_words(words: list[dict] | None) -> list[dict]:
    """Normaliza e ordena [{word, start, end}], descartando entradas vazias."""
    out: list[dict] = []
    for item in words or []:
        if not isinstance(item, dict):
            continue
        w = escape_ass_text(item.get("word") or item.get("text") or "")
        if not w:
            continue
        try:
            start = max(0.0, float(item.get("start", 0.0)))
            end = float(item.get("end", start + 0.15))
        except (TypeError, ValueError):
            continue
        if end <= start:
            end = start + 0.12
        out.append({"word": w, "start": round(start, 3), "end": round(end, 3)})
    out.sort(key=lambda x: (x["start"], x["end"]))
    return out


def agrupar_palavras(
    words: list[dict] | None,
    words_per_line: int = 3,
    gap_threshold: float = 0.75,
) -> list[dict]:
    """Agrupa palavras em frases respeitando limite de palavras e pausas naturais.

    Retorna lista de frases: [{"words": [...], "start": float, "end": float, "text": str}].
    """
    norm = normalize_words(words)
    if not norm:
        return []

    max_words = max(1, min(12, int(words_per_line or 3)))
    gap = max(0.05, min(5.0, float(gap_threshold if gap_threshold is not None else 0.75)))

    phrases: list[dict] = []
    bucket: list[dict] = []

    for w in norm:
        if bucket:
            pause = w["start"] - bucket[-1]["end"]
            if len(bucket) >= max_words or pause >= gap:
                phrases.append({
                    "words": bucket,
                    "start": bucket[0]["start"],
                    "end": bucket[-1]["end"],
                    "text": " ".join(x["word"] for x in bucket),
                })
                bucket = []
        bucket.append(w)

    if bucket:
        phrases.append({
            "words": bucket,
            "start": bucket[0]["start"],
            "end": bucket[-1]["end"],
            "text": " ".join(x["word"] for x in bucket),
        })

    return phrases


def _resolve_style(body: dict | None, width: int, height: int) -> dict:
    body = body or {}
    preset_key = str(body.get("preset") or "vox_editorial").strip().lower()
    base = dict(PRESETS.get(preset_key, PRESETS["vox_editorial"]))

    font_req = str(body.get("subtitle_font") or "").strip().lower()
    if font_req in FONTS:
        base["font"] = FONTS[font_req]

    pos_req = str(body.get("subtitle_pos") or base["pos"]).strip().lower()
    if pos_req in ("top", "middle", "center", "meio", "bottom"):
        base["pos"] = "middle" if pos_req in ("middle", "center", "meio") else pos_req

    if body.get("subtitle_size"):
        try:
            # Escala relativa ao PlayResY (1080/1920) quando informado em pontos (10..72)
            pts = max(10, min(72, int(body["subtitle_size"])))
            base["font_size"] = int(round(pts * (height / 540.0)))
        except (TypeError, ValueError):
            base["font_size"] = max(28, int(round(min(width, height) * base["size_ratio"] * 1.4)))
    else:
        base["font_size"] = max(28, int(round(min(width, height) * base["size_ratio"] * 1.4)))

    if body.get("subtitle_color"):
        base["color"] = str(body["subtitle_color"])
    if body.get("subtitle_accent_color") or body.get("highlight_color"):
        base["accent_color"] = str(body.get("subtitle_accent_color") or body.get("highlight_color"))
    if body.get("subtitle_border_color"):
        base["border_color"] = str(body["subtitle_border_color"])
    if body.get("subtitle_border") is not None:
        try:
            base["border"] = max(0, min(12, int(body["subtitle_border"])))
        except (TypeError, ValueError):
            pass
    if "uppercase" in body:
        base["uppercase"] = bool(body["uppercase"])
    if body.get("words_per_line") is not None:
        try:
            base["words_per_line"] = max(1, min(12, int(body["words_per_line"])))
        except (TypeError, ValueError):
            pass
    if body.get("gap_threshold") is not None:
        try:
            base["gap_threshold"] = max(0.05, min(5.0, float(body["gap_threshold"])))
        except (TypeError, ValueError):
            pass

    return base


def gerar_ass_word_level(
    words: list[dict] | None,
    width: int = 1080,
    height: int = 1920,
    style_opts: dict | None = None,
) -> tuple[str, int]:
    """Gera o conteúdo completo de um arquivo .ass com destaque da palavra ativa.

    Retorna (conteudo_ass, num_frases).
    """
    w = max(320, int(width or 1080))
    h = max(320, int(height or 1920))
    cfg = _resolve_style(style_opts, w, h)
    phrases = agrupar_palavras(
        words,
        words_per_line=cfg["words_per_line"],
        gap_threshold=cfg["gap_threshold"],
    )

    is_vertical = h > w
    if cfg["pos"] == "top":
        alignment = 8
        margin_v = int(round(h * (0.12 if is_vertical else 0.08)))
    elif cfg["pos"] == "middle":
        alignment = 5
        margin_v = 0
    else:
        # Área segura inferior: Reels/Shorts/TikTok ocupam ~18% da base
        alignment = 2
        margin_v = int(round(h * (0.18 if is_vertical else 0.10)))

    margin_lr = int(round(w * 0.07))
    primary_ass = hex_to_ass_bgr(cfg["color"], "&H00FFFFFF")
    accent_ass = hex_to_ass_bgr(cfg["accent_color"], "&H003BD4FF")
    border_ass = hex_to_ass_bgr(cfg["border_color"], "&H00000000")

    header = "\n".join([
        "[Script Info]",
        "ScriptType: v4.00+",
        f"PlayResX: {w}",
        f"PlayResY: {h}",
        "WrapStyle: 2",
        "ScaledBorderAndShadow: yes",
        "",
        "[V4+ Styles]",
        "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding",
        (
            f"Style: Default,{cfg['font']},{cfg['font_size']},{primary_ass},{accent_ass},"
            f"{border_ass},&H80000000,-1,0,0,0,100,100,0,0,1,{cfg['border']},{cfg['shadow']},"
            f"{alignment},{margin_lr},{margin_lr},{margin_v},1"
        ),
        "",
        "[Events]",
        "Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text",
    ])

    events: list[str] = []
    # Tag de cor ASS sem alpha usa &HBBGGRR& (6 dígitos)
    accent_tag = "&H" + accent_ass[4:] + "&"

    for phrase in phrases:
        pwords = phrase["words"]
        for idx, active in enumerate(pwords):
            t_start = active["start"]
            # Estende até o início da próxima palavra da mesma frase para evitar piscar
            if idx + 1 < len(pwords):
                t_end = max(active["end"], pwords[idx + 1]["start"])
            else:
                t_end = active["end"]
            if t_end <= t_start:
                t_end = t_start + 0.1

            tokens: list[str] = []
            for j, item in enumerate(pwords):
                txt = item["word"].upper() if cfg["uppercase"] else item["word"]
                if j == idx:
                    tokens.append(f"{{\\c{accent_tag}}}{txt}{{\\r}}")
                else:
                    tokens.append(txt)

            line = " ".join(tokens)
            events.append(
                f"Dialogue: 0,{format_ass_time(t_start)},{format_ass_time(t_end)},Default,,0,0,0,,{line}"
            )

    content = header + "\n" + "\n".join(events) + ("\n" if events else "")
    return content, len(phrases)
