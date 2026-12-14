"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useMemo, useState } from "react";
import { Search, ScrollText, FileText, Image as ImageIcon, Video, CheckCircle2, Send, Plug, CreditCard, ShieldCheck, KeyRound, GalleryHorizontalEnd, Newspaper, UserRound, BookOpen, Gamepad2, Box, Palette, ChevronDown, Workflow, Sparkles, Music, PersonStanding, Table, Scissors, SpellCheck, Bot } from "lucide-react";
import { sfetch } from "@/lib/api";

const CONSOLE = process.env.NEXT_PUBLIC_CONSOLE_URL ?? "";

type NavItem = { href: string; label: string; icon: typeof Search; badge?: string; section?: string; soOperador?: boolean };
type Group = { title: string; items: NavItem[] };

// Sidebar por FLUXO: CONTEÚDO (o post) → CRIAR (uma aba por tipo de peça) → ACERVO (galeria)
// → PUBLICAR → CONTA. Reorganizada em 2026-12-05: cada aba faz uma coisa, tudo o que se cria
// vai pra Galeria.
//
// `badge: "novo"` só no que é REALMENTE recente — quando um terço da barra é "novo", o selo
// deixa de significar qualquer coisa.
const GROUPS: Group[] = [
  {
    // CONTEÚDO = o post, na ordem em que se trabalha: pesquisar → resumir → escrever → juntar a
    // mídia → aprovar → publicar. Ideias, Calendário, Otimizar e Reaproveitar foram REMOVIDAS em
    // 2026-12-07 (pedido do dono: "o que não usamos vamos remover").
    // A "Mídia do post" é onde a peça ganha imagem/vídeo; CRIAR peça é nas abas do grupo Criar.
    title: "Conteúdo",
    items: [
      { href: "/esteira", label: "Esteira", icon: Workflow },
      // Piloto automático: o mesmo caminho da Esteira, andando sozinho (a Esteira é o manual).
      // Só operador até a Fase 5.
      { href: "/piloto", label: "Piloto automático", icon: Bot, soOperador: true },
      { href: "/", label: "Pesquisar", icon: Search },
      { href: "/resumo", label: "Resumo", icon: ScrollText },
      { href: "/editar", label: "Texto e legendas", icon: FileText },
      { href: "/midia", label: "Mídia do post", icon: ImageIcon },
      { href: "/aprovar", label: "Aprovar", icon: CheckCircle2 },
      { href: "/publicar", label: "Publicar", icon: Send },
    ],
  },
  {
    // CRIAR (2026-12-05, pedido do dono): UMA aba por tipo de peça — imagem é imagem, vídeo é
    // vídeo — e tudo o que se cria cai na GALERIA.
    // Layout simples: lista curta, sem subseções.
    title: "Criar",
    items: [
      // BIBLIOTECA (2026-12-10): personagens, cenários e elementos valem para imagem E vídeo.
      { href: "/biblioteca", label: "Biblioteca", icon: BookOpen },
      { href: "/imagem", label: "Imagem", icon: ImageIcon },
      // Vídeo = ateliê completo (2026-12-07): Estilo e direção → Roteiro → Storyboard → Montar vídeo →
      // Filme, mais a Biblioteca (personagens, cenários, elementos), Clipe rápido, Animar foto e
      // Cortes. O antigo grupo "Filme" (Roteiro/Personagens/Cenários/Elementos/Montagem) foi
      // absorvido aqui — as rotas antigas redirecionam.
      { href: "/video", label: "Vídeo", icon: Video },
      { href: "/audio", label: "Áudio", icon: Music },
      // ACABAMENTO: finalizar um vídeo que JÁ existe — outro formato, juntar, legendar, texto
      // animado. Entrou no grupo Criar em 2026-12-08 (pedido do dono); antes era grupo próprio.
      { href: "/acabamento", label: "Acabamento", icon: Scissors },
    ],
  },
  {
    // JOGOS E 3D: sprite 2D animado e malha 3D (.glb).
    title: "Jogos e 3D",
    items: [
      { href: "/sprite", label: "Sprites", icon: Gamepad2 },
      { href: "/3d", label: "3D", icon: Box },
      { href: "/animacao", label: "Animação", icon: PersonStanding },
    ],
  },
  {
    // GALERIA: tudo o que foi criado, de qualquer aba. É daqui que a Mídia do post e o Publicar
    // pegam. O grupo se chamava "Acervo" até 2026-12-08.
    title: "Galeria",
    items: [
      { href: "/galeria", label: "Galeria", icon: GalleryHorizontalEnd },
    ],
  },
  {
    // Aprovar e Publicar subiram para "Conteúdo" (2026-12-07): são as duas últimas etapas do
    // fluxo e ficavam separadas dele, no fim da barra.
    title: "Redes",
    items: [
      { href: "/publicacoes", label: "Histórico", icon: Newspaper },
      { href: "/conexoes", label: "Conexões", icon: Plug },
    ],
  },
  {
    title: "Conta",
    items: [
      // Marca e prompts: kit de marca, voz da marca e a biblioteca de prompts/personas — a rota
      // existia mas não estava no menu (só se chegava pelo seletor de prompts).
      { href: "/prompts", label: "Marca e prompts", icon: Sparkles },
      { href: "/pronuncia", label: "Pronúncia e voz", icon: SpellCheck },
      { href: "/paleta-de-cores", label: "Paleta de Cores", icon: Palette },
      { href: "/plano", label: "Plano e uso", icon: CreditCard },
      { href: "/conta", label: "Minha conta", icon: UserRound },
      { href: "/modelos", label: "Modelos", icon: Table },
      { href: "/ajuda", label: "Manual", icon: BookOpen },
    ],
  },
];

// Grupo com a página atual aberto por padrão; "" quando nenhuma rota bate (ex.: /admin).
function grupoAtivo(path: string): string {
  return GROUPS.find((g) => g.items.some((i) => i.href === path))?.title ?? GROUPS[0].title;
}

export function SideNav() {
  const path = usePathname();
  // Operador (RedFoxCode) vê o link pro painel admin; cliente comum não.
  const [operator, setOperator] = useState(false);
  useEffect(() => {
    sfetch("/api/me").then((r) => r.json()).then((u) => {
      if (u?.role === "operator" || u?.role === "admin") setOperator(true);
    }).catch(() => {});
  }, []);

  // ACORDEÃO: 27 itens em 4 grupos abertos ao mesmo tempo é o que deixou a barra gigante depois
  // da fusão do Estúdio (2026-08-01) — só o grupo da página atual abre sozinho; o resto fica
  // recolhido (só o título) até o clique. `aberto` é o CONJUNTO de grupos abertos (pode abrir
  // mais de um a mão); recalcula o padrão quando a navegação troca de grupo.
  const padrao = useMemo(() => grupoAtivo(path ?? ""), [path]);
  const [aberto, setAberto] = useState<Set<string>>(() => new Set([padrao]));
  // Ao trocar de grupo pela navegação, recolhe os anteriores para a barra não acumular grupos
  // abertos sem fim; cliques manuais em toggle() continuam livres (a lista rola internamente).
  const [padraoVisto, setPadraoVisto] = useState(padrao);
  if (padraoVisto !== padrao) {
    setPadraoVisto(padrao);
    setAberto(new Set([padrao]));
  }
  const toggle = (title: string) => setAberto((s) => {
    const n = new Set(s);
    if (n.has(title)) n.delete(title); else n.add(title);
    return n;
  });

  // <Link> e não <a href>: com <a> cada clique no menu recarregava a página inteira (perdia o que
  // estava digitado, o token de acesso em memória e reiniciava a central de tarefas). Sem
  // pré-carga: são ~27 itens e a maioria não é visitada.
  const link = ({ href, label, icon: Icon, badge }: NavItem) => (
    <Link key={href} href={href} prefetch={false} className={path === href ? "active" : ""} aria-current={path === href ? "page" : undefined}>
      <Icon size={17} /> {label}
      {badge && (
        <span style={{ marginLeft: "auto", fontSize: ".58rem", fontWeight: 700, letterSpacing: ".03em", textTransform: "uppercase", color: "#e8a48f", background: "rgba(226,74,49,.16)", border: "1px solid rgba(226,74,49,.32)", padding: "1px 6px", borderRadius: 999 }}>{badge}</span>
      )}
    </Link>
  );

  return (
    <>
      {GROUPS.map((g) => {
        const open = aberto.has(g.title);
        return (
          <div key={g.title}>
            <button type="button" className="navgroup" onClick={() => toggle(g.title)}
              style={{ display: "flex", alignItems: "center", justifyContent: "space-between", width: "100%", background: "none", border: "none", cursor: "pointer", font: "inherit" }}>
              {g.title}
              <ChevronDown size={13} style={{ transition: "transform .15s", transform: open ? "rotate(0deg)" : "rotate(-90deg)" }} />
            </button>
            {open && (
              <nav className="nav">
                {g.items.filter((i) => !i.soOperador || operator).map((item, idx, lista) => {
                  const prevSection = idx > 0 ? lista[idx - 1].section : undefined;
                  const enteringSection = item.section && item.section !== prevSection;
                  return (
                    <div key={item.href}>
                      {enteringSection && (
                        <div style={{ fontSize: ".62rem", fontWeight: 700, letterSpacing: ".04em", textTransform: "uppercase", opacity: 0.5, padding: "10px 12px 2px" }}>
                          {item.section}
                        </div>
                      )}
                      {link(item)}
                    </div>
                  );
                })}
              </nav>
            )}
          </div>
        );
      })}
      {operator && (
        <div>
          <div className="navgroup">Operador</div>
          <nav className="nav">
            {/* Chaves API: pesquisa + geração + publicação, num lugar só. Admin: painel de operação. */}
            <a href="/chaves-api" className={path === "/chaves-api" ? "active" : ""}><KeyRound size={17} /> Chaves API</a>
            <a href={`${CONSOLE}/admin`}><ShieldCheck size={17} /> Admin</a>
          </nav>
        </div>
      )}
    </>
  );
}
