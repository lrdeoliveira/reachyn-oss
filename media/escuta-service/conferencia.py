"""Compara o que a narração DEVIA dizer com o que o Whisper OUVIU.

Puro (sem Whisper, sem rede) para ser testável. O servidor chama `avaliar` com o texto do roteiro,
a transcrição e o idioma detectado.
"""
import re
import unicodedata
from difflib import SequenceMatcher

# Nota mínima de semelhança palavra a palavra. Abaixo disto a fala não é a do roteiro: frase em
# outro idioma, trecho cortado, palavra trocada. Folgado de propósito — o Whisper erra nome de
# marca e grafia, e um falso alarme faz pagar a narração duas vezes.
NOTA_MINIMA = 0.70
# Abaixo disto de palavras o texto é curto demais para a nota significar alguma coisa.
MIN_PALAVRAS = 4
# Confiança mínima do detector de idioma para acusar idioma errado.
PROB_IDIOMA = 0.60


def normalizar(texto):
    """Minúsculas, sem acento, sem pontuação. Tira números: "2026" é lido "dois mil e vinte e
    seis" e o Whisper às vezes devolve em dígito, às vezes por extenso — compará-los só gera
    falso alarme."""
    t = unicodedata.normalize("NFKD", texto or "").lower()
    t = "".join(c for c in t if not unicodedata.combining(c))
    t = re.sub(r"\[[^\]]*\]|<[^>]*>", " ", t)  # marcações de emoção/pausa do roteiro ([sussurrando])
    t = re.sub(r"[^a-z0-9\s]", " ", t)
    return [p for p in t.split() if not any(ch.isdigit() for ch in p)]


def idioma_base(codigo):
    return (codigo or "").split("-")[0].split("_")[0].lower()


def avaliar(esperado, ouvido, idioma_esperado, idioma_detectado, prob_idioma):
    """→ dict {ok, nota, motivo}. `motivo` vazio quando ok."""
    a, b = normalizar(esperado), normalizar(ouvido)
    # Cobertura do roteiro: quantas palavras dele foram ouvidas, na ordem. Palavra A MAIS no áudio
    # não pesa (número por extenso, "pra" no lugar de "para" vira 1 troca, não 2).
    if a:
        casadas = sum(m.size for m in SequenceMatcher(None, a, b, autojunk=False).get_matching_blocks())
        nota = round(casadas / len(a), 3)
    else:
        nota = 1.0
    esp, det = idioma_base(idioma_esperado), idioma_base(idioma_detectado)
    if esp and det and esp != det and (prob_idioma or 0) >= PROB_IDIOMA:
        return {"ok": False, "nota": nota, "motivo": f"idioma: esperado {esp}, ouvido {det}"}
    if not b and a:
        return {"ok": False, "nota": 0.0, "motivo": "áudio sem fala"}
    if len(a) < MIN_PALAVRAS:
        return {"ok": True, "nota": nota, "motivo": ""}
    if nota < NOTA_MINIMA:
        return {"ok": False, "nota": nota, "motivo": f"fala diferente do roteiro (nota {nota:.2f})"}
    return {"ok": True, "nota": nota, "motivo": ""}


# Frase em outro idioma no MEIO da fala: o idioma do áudio inteiro continua "pt" e, pedindo
# transcrição em português, o Whisper TRADUZ a frase inglesa — a nota fica alta e o defeito
# passa (medido 2026-12-12: "I need to find help" virou "Eu preciso encontrar ajuda"). Por isso
# o idioma é perguntado frase a frase. Frase curta confunde (1,3 s de "Ai, minha cabeça!" saiu
# "es" a 72%), daí o piso de duração e de confiança.
FRASE_MIN_SEG = 1.5
FRASE_PROB = 0.90


def trechos_estrangeiros(frases, idioma_esperado):
    """frases: [{inicio, fim, idioma, prob, texto}] → as que estão em outro idioma com certeza."""
    esp = idioma_base(idioma_esperado)
    return [f for f in frases
            if (f["fim"] - f["inicio"]) >= FRASE_MIN_SEG and idioma_base(f["idioma"]) != esp and f["prob"] >= FRASE_PROB]
