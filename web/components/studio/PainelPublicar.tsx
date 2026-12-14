"use client";

// 🚀 Passo Publicar do Estúdio: resumo da peça, prévia por rede, perfis, redes, Reddit, YouTube,
// selo de IA, republicar e agendar. Estado e ações em usePublicacao.

import { NET, NetworkPreviewTabs } from "@/components/NetworkPreview";
import { INP } from "@/components/ui/Etapas";
import { getActiveTenant } from "@/lib/api";
import { CARD as card, mediaNetsOf, type Media } from "./tipos";
import type { Publicacao } from "./usePublicacao";

const CONSOLE = process.env.NEXT_PUBLIC_CONSOLE_URL ?? "";

export function PainelPublicar({ pub, keyword, texts, media, pubPlatforms, previewNet, setPreviewNet, anyBusy, busy, go }: {
  pub: Publicacao;
  keyword: string;
  texts: Record<string, string>;
  media: Media[];
  pubPlatforms: string[];
  previewNet: string;
  setPreviewNet: (p: string) => void;
  anyBusy: boolean;
  busy: string | null;
  go: (path: string) => void;
}) {
  const {
    setPubSel, redditSubreddit, setRedditSubreddit, redditAlvo, setRedditAlvo, redditFormato, setRedditFormato,
    redditTitulo, setRedditTitulo, atendidos, entregueNaRede, republicar, setRepublicar, seloIa, setSeloIa,
    youtubeTitulo, setYoutubeTitulo, tituloNota, agendadoPara, agendarEm, setAgendarEm, conns,
    publicar, agendar, desagendar, selectedProfiles, toggleProfile, isConnected, netMeta, selectedPubs, aEnviar, togglePub,
  } = pub;
  const inp = INP;
  return (
    <div style={{ display: "flex", flexDirection: "column", gap: 14, marginTop: 14 }}>
      <div style={card}>
        <p><strong>Tema:</strong> {keyword}</p>
        <p><strong>Plataformas:</strong> {selectedPubs.join(", ") || "—"}{selectedPubs.length < pubPlatforms.length ? ` (${selectedPubs.length} de ${pubPlatforms.length} selecionadas)` : ""}</p>
        <p><strong>Mídia:</strong> {media.filter((m) => m.kind === "image").length} imagem(ns) · {media.filter((m) => m.kind === "video").length} vídeo(s)</p>
        <p style={{ color: "var(--muted)", fontSize: ".85rem" }}>
          {media.some((m) => m.kind === "video")
            ? "→ Será anexado o vídeo mais recente nas redes."
            : media.some((m) => m.kind === "image")
            ? `→ Serão anexadas até 4 imagens nas redes; a 1ª vira capa no blog.`
            : "→ Sem mídia: publica só o texto."}
        </p>
      </div>

      {/* Pré-visualização do que vai ao ar (com atalho pra editar) */}
      {pubPlatforms.length > 0 && (
        <div style={card}>
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 6, gap: 8 }}>
            <strong style={{ fontSize: ".95rem" }}>👁 Como vai ficar</strong>
            <button className="btn edit sm" onClick={() => go("/editar")}>✏️ Editar conteúdo</button>
          </div>
          <NetworkPreviewTabs
            platforms={pubPlatforms}
            active={previewNet || pubPlatforms[0]}
            onActive={setPreviewNet}
            texts={texts}
            medias={media.filter((m) => { if (m.scene) return false; const ns = mediaNetsOf(m); const net = previewNet || pubPlatforms[0]; return ns.length === 0 || ns.includes(net); }).map((m) => ({ url: m.url, kind: m.kind }))}
          />
        </div>
      )}

      {/* Perfis-alvo (multi-perfil): marque 1+ perfis; publica em todos os marcados de uma vez. */}
      {conns.profiles.length > 0 && (
        <div style={card}>
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 8, gap: 8, flexWrap: "wrap" }}>
            <strong>👥 Perfis — onde publicar</strong>
            <a className="btn edit sm" href="/conexoes">Gerenciar perfis</a>
          </div>
          {conns.profiles.map((prof) => {
            const on = selectedProfiles.includes(prof.id);
            const nets = [...new Set(prof.accounts.map((a) => a.platform))];
            return (
              <label key={prof.id} style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, padding: "8px 0", borderTop: "1px solid var(--line)", cursor: "pointer", opacity: on ? 1 : 0.55 }}>
                <span style={{ display: "flex", alignItems: "center", gap: 8 }}>
                  <input type="checkbox" checked={on} onChange={() => toggleProfile(prof.id)} style={{ width: 16, height: 16, cursor: "pointer" }} />
                  {prof.name}{prof.is_default ? " (padrão)" : ""}
                </span>
                <span className="txt" style={{ color: "var(--muted)", fontSize: ".8rem" }}>{prof.accounts.length} conta(s){nets.length ? ": " + nets.join(", ") : ""}</span>
              </label>
            );
          })}
          <p className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", margin: "6px 0 0" }}>Marque 1 ou mais perfis. Cada rede selecionada abaixo é postada em todos os perfis marcados que a tenham conectada.</p>
        </div>
      )}

      {/* #5: seleção de destino + conexões — marque as redes a publicar (checkbox) */}
      <div style={card}>
        <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginBottom: 8, gap: 8, flexWrap: "wrap" }}>
          <strong>🔗 Publicar em — selecione as redes</strong>
          <div style={{ display: "flex", gap: 8 }}>
            {pubPlatforms.length > 1 && (
              <button className="btn edit sm" onClick={() => setPubSel(selectedPubs.length === pubPlatforms.length ? [] : null)}>{selectedPubs.length === pubPlatforms.length ? "Limpar seleção" : "Selecionar todas"}</button>
            )}
            <a className="btn edit sm" href="/conexoes">Gerenciar</a>
          </div>
        </div>
        {pubPlatforms.length === 0 ? (
          <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
            <p className="txt" style={{ color: "var(--peach)", margin: 0, fontSize: ".9rem", lineHeight: 1.5 }}>
              ⚠️ Nenhuma rede tem <strong>legenda</strong> ainda — e um post precisa de <strong>mídia + texto</strong>. Sua mídia está pronta; falta o texto por rede pra poder publicar.
            </p>
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
              <a className="btn ok sm" href="/editar">✍️ Escrever / gerar as legendas</a>
            </div>
            <p className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", margin: 0 }}>
              Numa <strong>história</strong>, o texto se gera no rodapé <strong>“🎬 Juntar tudo → ✍️ Gerar textos do post”</strong>. Em qualquer rascunho, dá pra escrever/gerar em <strong>Conteúdo / Legendas</strong>.
            </p>
          </div>
        ) : pubPlatforms.map((p) => {
          const ok = isConnected(p); const meta = netMeta(p); const on = selectedPubs.includes(p);
          return (
            <label key={p} style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, padding: "8px 0", borderTop: "1px solid var(--line)", cursor: "pointer", opacity: on ? 1 : 0.55 }}>
              <span style={{ display: "flex", alignItems: "center", gap: 8, textTransform: "capitalize" }}>
                <input type="checkbox" checked={on} onChange={() => togglePub(p)} style={{ accentColor: NET[p]?.color || "var(--red)", width: 16, height: 16, cursor: "pointer" }} />
                {meta?.icon ? meta.icon + " " : ""}{meta?.label || p}
                {entregueNaRede(p).perfis.length > 0 && (
                  <span title="Este destino já recebeu esta peça — não será enviado de novo" style={{ fontSize: ".66rem", fontWeight: 700, textTransform: "none", padding: "1px 7px", borderRadius: 999, background: "rgba(52,168,83,.16)", color: "#7bd18a" }}>
                    {entregueNaRede(p).todos ? "já publicado" : `já publicado em ${entregueNaRede(p).perfis.join(", ")}`}
                  </span>
                )}
              </span>
              {ok
                ? <span style={{ fontSize: ".78rem", color: "var(--green,#3fb950)" }}>✅ conectada</span>
                : <a className="btn ok xs" href={p === "blog" ? "/conexoes" : `${CONSOLE}/connect/${p}${getActiveTenant() ? `?__tenant=${encodeURIComponent(getActiveTenant())}` : ""}`} onClick={(e) => e.stopPropagation()}>Conectar →</a>}
            </label>
          );
        })}
      </div>

      {selectedPubs.includes("reddit") && (
        <div style={{ display: "flex", flexDirection: "column", gap: 5, margin: "2px 0" }}>
          <label className="txt" style={{ color: "var(--muted)", fontSize: ".8rem" }}>👽 Onde publicar no Reddit</label>
          {/* O alvo é OBRIGATÓRIO e tem dois sabores: comunidade (r/) ou o próprio perfil (u/).
              O estado guarda o prefixo junto, porque é ele que o servidor traduz na hora de
              publicar — e é o que o repost precisa repetir. */}
          <div style={{ display: "flex", alignItems: "center", gap: 4, maxWidth: 340 }}>
            <select
              value={redditAlvo}
              onChange={(e) => setRedditAlvo(e.target.value as "r" | "u")}
              style={{ ...inp, flex: "none", width: 64, padding: "8px 6px" }}
              title="r/ = comunidade · u/ = seu perfil"
            >
              <option value="r">r/</option>
              <option value="u">u/</option>
            </select>
            <input value={redditSubreddit} onChange={(e) => setRedditSubreddit(e.target.value.replace(/^\/?([ru]\/)?/i, ""))} placeholder="RedFoxCode" style={{ ...inp, padding: "8px 10px" }} />
          </div>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".72rem" }}>
            {redditAlvo === "u"
              ? "Publica no SEU perfil do Reddit (u/) — sem regras de moderação de comunidade."
              : "Publica na comunidade (r/). Cada comunidade tem regras próprias e pode remover o post."}
          </span>

          <label className="txt" style={{ color: "var(--muted)", fontSize: ".8rem", marginTop: 6 }}>Formato do post</label>
          <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
            {([["imagem", "🖼️ Imagem + texto no 1º comentário"], ["texto", "📝 Tudo no post (sem imagem)"]] as const).map(([v, rotulo]) => (
              <label key={v} className="txt" style={{ display: "flex", alignItems: "center", gap: 5, fontSize: ".82rem", cursor: "pointer" }}>
                <input type="radio" name="reddit-formato" checked={redditFormato === v} onChange={() => setRedditFormato(v)} />
                {rotulo}
              </label>
            ))}
          </div>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".72rem" }}>
            {redditFormato === "imagem"
              ? "A imagem aparece no feed com o título, e o texto completo entra logo abaixo como 1º comentário — é assim que se faz no Reddit, porque post de imagem não tem corpo."
              : "O texto inteiro é publicado no corpo do post, mas a imagem entra só como LINK: o Reddit não embute imagem em post de texto."}
          </span>

          {/* O título é permanente no Reddit (não dá pra editar depois de publicar), então ele
              aparece aqui ANTES de ir — e não montado por dedução em cima do texto da peça. */}
          <label className="txt" style={{ color: "var(--muted)", fontSize: ".8rem", marginTop: 6 }}>
            Título do post {redditFormato === "imagem" && <b>(é o texto que vai junto com a imagem)</b>}
          </label>
          <textarea
            value={redditTitulo}
            onChange={(e) => setRedditTitulo(e.target.value.slice(0, 300))}
            rows={2}
            placeholder={(texts.reddit || "").split("\n").find((l) => l.trim()) || "Em branco = a 1ª linha do texto do Reddit"}
            style={{ ...inp, resize: "vertical" }}
          />
          <span className="txt" style={{ color: redditTitulo.length > 285 ? "#ff9b8a" : "var(--muted)", fontSize: ".72rem" }}>
            {redditTitulo.length}/300 · em branco = a 1ª linha do texto do Reddit. O Reddit NÃO deixa editar o título depois de publicado.
          </span>
        </div>
      )}
      {selectedPubs.includes("youtube") && (
        <div style={{ display: "flex", flexDirection: "column", gap: 5, margin: "2px 0" }}>
          <label className="txt" style={{ color: "var(--muted)", fontSize: ".8rem" }}>▶️ Título do vídeo no YouTube</label>
          <input value={youtubeTitulo} onChange={(e) => setYoutubeTitulo(e.target.value.slice(0, 100))} placeholder={keyword || "Em branco = o tema da peça"} style={{ ...inp, padding: "9px 12px", maxWidth: 640 }} />
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".72rem" }}>
            {youtubeTitulo.length}/100 · em branco = vai o tema da peça ({keyword || "—"}).
          </span>
          {tituloNota && (
            <div style={{ ...card, padding: 10, maxWidth: 640 }}>
              <strong style={{ fontSize: ".85rem", color: tituloNota.pontos >= 80 ? "#7bd18a" : tituloNota.pontos >= 50 ? "#e8c766" : "#ff9b8a" }}>Nota do título: {tituloNota.pontos}/100</strong>
              <ul style={{ margin: "6px 0 0", paddingLeft: 0, listStyle: "none", display: "flex", flexDirection: "column", gap: 2 }}>
                {tituloNota.itens.map((it) => (
                  <li key={it.criterio} className="txt" style={{ fontSize: ".76rem", color: it.pontos > 0 ? "var(--muted)" : "var(--text)" }}>
                    {it.pontos > 0 ? "✅" : "▫️"} {it.criterio} <span style={{ opacity: 0.7 }}>({it.pontos}/{it.max})</span>{it.dica ? ` — ${it.dica}` : ""}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      )}
      <label className="txt" style={{ display: "flex", alignItems: "flex-start", gap: 8, fontSize: ".84rem", cursor: "pointer", maxWidth: 640 }}>
        <input type="checkbox" checked={seloIa} onChange={(e) => setSeloIa(e.target.checked)} style={{ width: 16, height: 16, marginTop: 2, cursor: "pointer" }} />
        <span>
          Declarar que a mídia foi gerada por IA.
          <span style={{ display: "block", color: "var(--muted)", fontSize: ".76rem" }}>YouTube, Instagram, Facebook, TikTok, X e Pinterest mostram o selo de conteúdo de IA. Desmarque só se a imagem ou o vídeo forem seus (foto ou gravação).</span>
        </span>
      </label>
      {atendidos.length > 0 && (
        <label className="txt" style={{ display: "flex", alignItems: "flex-start", gap: 8, fontSize: ".84rem", cursor: "pointer", maxWidth: 640 }}>
          <input type="checkbox" checked={republicar} onChange={(e) => setRepublicar(e.target.checked)} style={{ width: 16, height: 16, marginTop: 2, cursor: "pointer" }} />
          <span>
            Publicar de novo em {atendidos.map((d) => `${d.profile} · ${d.platform}`).join(", ")}.
            <span style={{ display: "block", color: "var(--muted)", fontSize: ".76rem" }}>Desmarcado, {atendidos.length > 1 ? "esses destinos já receberam esta peça e ficam" : "esse destino já recebeu esta peça e fica"} de fora — só vai o que ainda não foi ao ar. Marcar vale só para {atendidos.length > 1 ? "eles" : "ele"}.</span>
          </span>
        </label>
      )}
      {pubPlatforms.length > 0 && !selectedPubs.some(isConnected) && (
        <p className="txt" style={{ color: "#ff9b8a", fontSize: ".85rem", margin: 0 }}>⚠ Nenhuma rede selecionada está conectada — marque ao menos uma rede conectada para publicar.</p>
      )}
      {agendadoPara && (
        <div style={{ ...card, display: "flex", alignItems: "center", justifyContent: "space-between", gap: 10, flexWrap: "wrap", borderColor: "var(--line2)" }}>
          <span className="txt" style={{ fontSize: ".9rem" }}>🗓️ Agendado para <strong>{new Date(agendadoPara).toLocaleString("pt-BR", { dateStyle: "short", timeStyle: "short" })}</strong></span>
          <button className="btn no sm" disabled={anyBusy} onClick={desagendar}>Cancelar agendamento</button>
        </div>
      )}
      <div style={{ display: "flex", gap: 10, flexWrap: "wrap", alignItems: "center" }}>
        <button className="btn ok auto" style={{ minWidth: "min(200px, 100%)" }} disabled={anyBusy || aEnviar.length === 0} onClick={publicar}>{busy === "submit" ? "Publicando..." : `🚀 Publicar agora${aEnviar.length > 0 ? ` (${aEnviar.length})` : ""}`}</button>
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".82rem" }}>ou</span>
        <input type="datetime-local" value={agendarEm} onChange={(e) => setAgendarEm(e.target.value)} style={{ ...inp, width: "auto", padding: "9px 10px" }} aria-label="Data e hora da publicação" />
        <button className="btn edit auto" disabled={anyBusy || !agendarEm || aEnviar.length === 0} onClick={agendar}>{busy === "schedule" ? "Agendando..." : agendadoPara ? "🗓️ Reagendar" : "🗓️ Agendar"}</button>
      </div>
    </div>
  );
}
