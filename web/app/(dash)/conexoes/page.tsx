"use client";

import { getActiveTenant, sfetch } from "@/lib/api";
import { esquecerEntradas, useParametroDeEntrada } from "@/lib/navegador";
import { useEffect, useState } from "react";
import { confirmar } from "@/components/ui/Dialogo";
import { CanalDoPerfil } from "@/components/CanalDoPerfil";

// A seção "Blog & outros" (conexão por chave — só WordPress) saiu em 2026-07-29: o produto não
// publica mais em blog, não havia nenhuma conexão salva, e o formulário guardava credencial sem
// validar nada. Sobrou o que se usa: perfis + redes sociais por OAuth.
type Conn = { id: string; platform: string; label: string; status: string; detail: string };
type Network = { key: string; label: string; icon: string };
type Account = { id: string; platform: string; name: string };
type Profile = { id: string; name: string; is_default: boolean; zernio_profile_id: string | null; accounts: Account[] };
type ContaPropria = { disponivel: boolean; ligada: boolean; vagas_gratis: number };

// Volta do "Ativar minhas redes grátis" (o console redireciona com ?gratis=…).
const GRATIS_MSG: Record<string, string> = {
  ok: "✅ Redes grátis ativadas. As próximas redes que você conectar usam as vagas grátis da sua conta.",
  cancelado: "A ativação foi cancelada. Você pode tentar de novo quando quiser.",
  erro: "❌ Não conseguimos concluir a ativação. Tente de novo; se continuar, fale com o suporte.",
};

const CONSOLE = process.env.NEXT_PUBLIC_CONSOLE_URL ?? "";
// Navegação de página inteira não leva o header X-Tenant-Id: a marca ativa vai na query (__tenant).
const marcaParam = () => (getActiveTenant() ? `&__tenant=${encodeURIComponent(getActiveTenant())}` : "");

/** Falha de leitura NÃO é "nenhuma rede conectada": dizer isso levava a reconectar o que já estava ligado. */
async function buscarConexoes() {
  const r = await sfetch("/api/connections").catch(() => null);
  return r?.ok ? await r.json().catch(() => null) : null;
}

export default function ConexoesPage() {
  const [, setConns] = useState<Conn[]>([]);
  const [networks, setNetworks] = useState<Network[]>([]);
  const [profiles, setProfiles] = useState<Profile[]>([]);
  const [propria, setPropria] = useState<ContaPropria | null>(null);
  const [loaded, setLoaded] = useState(false); // a lista leva 1-2 s (consulta as redes de cada perfil)
  const [busy, setBusy] = useState(false);
  // undefined = ninguém mexeu ainda: vale o aviso que veio na URL (?gratis=…).
  const [msgSt, setMsg] = useState<string | null | undefined>(undefined);
  // Adicionar perfil (novo ou registrar um já existente no conector social pelo id)
  const [addOpen, setAddOpen] = useState(false);
  const [addName, setAddName] = useState("");
  const [addExisting, setAddExisting] = useState("");
  // "+ Adicionar rede": perfil com o seletor aberto e a rede escolhida
  const [addNet, setAddNet] = useState<string | null>(null);
  const [netSel, setNetSel] = useState("");

  // Busca e aplicação separadas: o efeito de entrada só dispara a busca e o estado muda quando a
  // resposta chega (sem setState síncrono no efeito — revisão 6).
  function load() {
    return buscarConexoes().then(aplicar);
  }
  function aplicar(d: Awaited<ReturnType<typeof buscarConexoes>>) {
    if (!d) { setMsg("❌ Não foi possível carregar suas conexões agora. Recarregue a página; nada foi alterado."); setLoaded(true); return; }
    setConns(d.connections ?? []);
    setNetworks(d.networks ?? []);
    setProfiles(d.profiles ?? []);
    setPropria(d.conta_propria ?? null);
    setLoaded(true);
  }
  useEffect(() => { void buscarConexoes().then(aplicar); }, []);

  // Gate de teto de redes (backend redireciona pra cá com ?erro=limite_redes&limite=N) e aviso
  // do plano grátis (?gratis=…). Lidos na entrada e tirados do endereço: não reaparecem no refresh.
  const erroUrl = useParametroDeEntrada("erro");
  const limiteUrl = useParametroDeEntrada("limite");
  const gratisUrl = useParametroDeEntrada("gratis");
  const limitWarn = erroUrl !== "limite_redes" ? null : limiteUrl
    ? `Você atingiu o limite de ${limiteUrl} rede(s) por perfil do seu plano. Remova uma rede ou aumente o limite.`
    : "Você atingiu o limite de redes do seu plano.";
  const msg = msgSt !== undefined ? msgSt : gratisUrl && GRATIS_MSG[gratisUrl] ? GRATIS_MSG[gratisUrl] : null;
  useEffect(() => {
    if (limitWarn || (gratisUrl && GRATIS_MSG[gratisUrl])) window.history.replaceState({}, "", window.location.pathname);
    return () => esquecerEntradas("erro", "limite", "gratis");
  }, [limitWarn, gratisUrl]);

  async function desligarPropria() {
    if (!(await confirmar("Desligar sua conta? As redes conectadas nela deixam de publicar pelo Reachyn.", { perigo: true, confirmar: "Desligar" }))) return;
    await sfetch("/api/connections/conta-propria", { method: "DELETE" });
    await load();
  }


  async function addProfile() {
    if (!addName.trim()) { setMsg("❌ Dê um nome ao perfil."); return; }
    setBusy(true); setMsg(null);
    const r = await sfetch("/api/connections/profile", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ name: addName.trim(), zernio_profile_id: addExisting.trim() || undefined }),
    });
    const d = await r.json();
    setBusy(false);
    if (d.ok) { setMsg(`✅ Perfil "${addName.trim()}" criado.`); setAddOpen(false); setAddName(""); setAddExisting(""); await load(); }
    else setMsg(`❌ ${d.error || "não foi possível criar o perfil"}`);
  }

  async function disconnect(accountId: string) {
    if (!(await confirmar("Desconectar esta rede?", { perigo: true, confirmar: "Desconectar" }))) return;
    await sfetch("/api/connections", { method: "DELETE", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ accountId }) });
    await load();
  }

  const totalAccounts = profiles.reduce((n, p) => n + p.accounts.length, 0);

  return (
    <>
      <h1 className="h1">Conexões</h1>
      <div style={{ border: "1px solid rgba(245,158,11,.4)", background: "rgba(245,158,11,.08)", borderRadius: 10, padding: "10px 14px", margin: "8px 0 14px", fontSize: ".9rem", lineHeight: 1.5 }}>
        ⚠️ <strong>Antes de conectar:</strong> esteja com a conta da rede social <strong>logada neste navegador</strong>. A conexão abre o login da própria plataforma — se você não estiver logado (ou estiver na conta errada), ela conecta a conta errada ou falha.
      </div>
      <p className="sub">
        Cada <strong>perfil</strong> é um conjunto de contas (ex.: Marca, Pessoal, Cliente X). Crie quantos precisar —
        ao publicar, você escolhe em quais perfis postar.
        {loaded && ` ${totalAccounts} rede(s) conectada(s).`}
      </p>

      {limitWarn && (
        <div className="card" style={{ background: "rgba(227,179,65,.12)", border: "1px solid #e3b341", padding: "12px 16px", margin: "10px 0" }}>
          <p className="txt" style={{ color: "#e3b341", margin: 0 }}>⚠️ {limitWarn}</p>
        </div>
      )}

      {/* ───── Ativar minhas redes grátis: conta própria do cliente no motor de publicação (2026-12-08) ───── */}
      {loaded && propria?.disponivel && !propria.ligada && (
        <div className="card" style={{ padding: 16, margin: "10px 0 14px", border: "1px solid rgba(52,211,153,.45)", background: "rgba(52,211,153,.07)" }}>
          <strong style={{ fontSize: "1.02rem" }}>🆓 Ative suas {propria.vagas_gratis} redes grátis</strong>
          <p className="txt" style={{ margin: "6px 0 10px", lineHeight: 1.5 }}>
            Com uma conta sua e gratuita no conector social, o serviço que publica nas redes, as {propria.vagas_gratis} primeiras redes não custam nada.
          </p>
          <ol className="txt" style={{ margin: "0 0 12px", paddingLeft: 20, lineHeight: 1.7 }}>
            <li>Crie sua conta grátis em <a href="https://zernio.com" target="_blank" rel="noopener noreferrer" style={{ textDecoration: "underline" }}>zernio.com</a> com o seu e-mail (Google, GitHub ou e-mail; não precisa de cartão) e confirme o e-mail.</li>
            <li>Volte aqui e clique em <strong>Ativar</strong>: você entra na sua conta, autoriza o Reachyn e volta para esta tela.</li>
          </ol>
          <a className="btn ok sm" style={{ display: "inline-block", width: "auto" }} href={`${CONSOLE}/zernio/conectar`}>Ativar</a>
        </div>
      )}
      {loaded && propria?.ligada && (
        <div className="txt" style={{ display: "flex", alignItems: "center", justifyContent: "space-between", gap: 8, flexWrap: "wrap", margin: "6px 0 12px", color: "var(--muted)" }}>
          <span>🆓 Redes grátis ativas: as {propria.vagas_gratis} primeiras redes da sua conta não são cobradas.</span>
          <button className="btn edit xs" onClick={desligarPropria}>desligar</button>
        </div>
      )}

      {/* ───── Adicionar perfil ───── */}
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", margin: "8px 0", gap: 8, flexWrap: "wrap" }}>
        <h2 className="h2" style={{ margin: 0 }}>Perfis de redes</h2>
        <button className="btn ok sm" onClick={() => { setAddOpen((o) => !o); setMsg(null); }}>+ Adicionar perfil</button>
      </div>
      {addOpen && (
        <div className="card" style={{ padding: 16, marginBottom: 12, display: "flex", flexDirection: "column", gap: 10 }}>
          <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem" }}>Nome do perfil</label>
            <input value={addName} placeholder="ex: Pessoal, Marca BR, Cliente X" onChange={(e) => setAddName(e.target.value)} style={{ background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8, padding: "10px 12px", fontSize: ".9rem" }} />
          </div>
          <div style={{ display: "flex", flexDirection: "column", gap: 4 }}>
            <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem" }}>ID de profile existente <span style={{ fontWeight: 400 }}>(opcional — em branco cria um novo)</span></label>
            <input value={addExisting} placeholder="deixe vazio para criar um perfil novo" onChange={(e) => setAddExisting(e.target.value)} style={{ background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8, padding: "10px 12px", fontSize: ".9rem", fontFamily: "ui-monospace, monospace" }} />
          </div>
          <div>
            <button className="btn ok" disabled={busy} onClick={addProfile}>{busy ? "Criando..." : "Criar perfil"}</button>
          </div>
        </div>
      )}

      {/* ───── Perfis: cada um com sua grade de redes (OAuth white-label, 1 clique) ───── */}
      {!loaded && <p className="txt" style={{ color: "var(--muted)" }}>Carregando perfis…</p>}
      {loaded && profiles.length === 0 && <p className="txt" style={{ color: "var(--muted)" }}>Nenhum perfil ainda. Crie o primeiro acima.</p>}
      {profiles.map((prof) => (
        <section key={prof.id} className="card" style={{ padding: 16, marginBottom: 16 }}>
          <div style={{ display: "flex", alignItems: "center", gap: 8, marginBottom: 10, flexWrap: "wrap" }}>
            <strong style={{ fontSize: "1.02rem" }}>{prof.name}</strong>
            {prof.is_default && <span className="badge" style={{ background: "rgba(96,165,250,.15)", color: "#60a5fa" }}>padrão</span>}
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".8rem" }}>· {prof.accounts.length} conta(s)</span>
          </div>
          {/* Só o que está conectado; redes novas entram pelo "+ Adicionar rede" (tela enxuta, 2026-12-08). */}
          {prof.accounts.length === 0 ? (
            <p className="txt" style={{ color: "var(--muted)", margin: "0 0 10px" }}>Nenhuma rede conectada neste perfil.</p>
          ) : (
            <div style={{ display: "flex", flexDirection: "column", gap: 6, marginBottom: 10 }}>
              {prof.accounts.map((a) => {
                const n = networks.find((x) => x.key === a.platform);
                return (
                  <div key={a.id} style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, padding: "8px 12px", border: "1px solid var(--line)", borderRadius: 8, background: "var(--bg2)" }}>
                    <span className="txt" style={{ margin: 0 }}>{n?.icon} <strong>{n?.label ?? a.platform}</strong> <span style={{ color: "var(--muted)" }}>· {a.name}</span></span>
                    <button className="btn edit xs" onClick={() => disconnect(a.id)}>remover</button>
                  </div>
                );
              })}
            </div>
          )}
          {addNet === prof.id ? (
            <div style={{ display: "flex", gap: 8, flexWrap: "wrap", alignItems: "center" }}>
              <select value={netSel} onChange={(e) => setNetSel(e.target.value)} style={{ background: "var(--bg2)", color: "var(--text)", border: "1px solid var(--line)", borderRadius: 8, padding: "8px 10px", fontSize: ".9rem" }}>
                <option value="">Escolha a rede…</option>
                {networks.map((n) => <option key={n.key} value={n.key}>{n.icon} {n.label}</option>)}
              </select>
              {/* Navegação completa → 302 pro OAuth da rede (no PERFIL escolhido) → volta pro Reachyn. */}
              {netSel
                ? <a className="btn ok" style={{ flex: "none" }} href={`${CONSOLE}/connect/${netSel}?profile=${prof.id}${marcaParam()}`}>Conectar</a>
                : <span className="btn" style={{ flex: "none", opacity: 0.5, cursor: "not-allowed" }}>Conectar</span>}
              <button className="btn edit" style={{ flex: "none" }} onClick={() => { setAddNet(null); setNetSel(""); }}>cancelar</button>
            </div>
          ) : (
            <div><button className="btn edit sm" style={{ width: "auto", display: "inline-block" }} onClick={() => { setAddNet(prof.id); setNetSel(""); }}>+ Adicionar rede</button></div>
          )}
          {/* 📺 Arquivo do canal: link da descrição, horários do lote, regras da checagem e backlog de temas. */}
          <CanalDoPerfil profileId={prof.id} />
        </section>
      ))}

      {msg && <p className="txt" style={{ marginTop: 14 }}>{msg}</p>}
    </>
  );
}
