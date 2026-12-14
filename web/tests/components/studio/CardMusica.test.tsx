import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";
import { CardMusica } from "@/components/studio/CardMusica";
import type { Musica } from "@/components/studio/useMusica";

// Música com letra: o seletor mostra o Eleven Music v2.5 e, com letra nele, avisa o teto de 120 s.

function musica(extra: Partial<Musica> = {}): Musica {
  return {
    musicPrompt: "pop brasileiro", setMusicPrompt: vi.fn(), musicInstrumental: false, setMusicInstrumental: vi.fn(),
    musicLyrics: "", setMusicLyrics: vi.fn(), elevenComLetra: false, musicSeconds: 60, setMusicSeconds: vi.fn(),
    musicModel: "", setMusicModel: vi.fn(),
    musicasDisponiveis: [
      { slug: "audio-lyria-pro", display_name: "Lyria 3 Pro (Música inteira)", kind: "audio", subtype: "music" },
      { slug: "audio-eleven-music-25", display_name: "Eleven Music v2.5", kind: "audio", subtype: "music" },
    ],
    gerarMusica: vi.fn(), ...extra,
  } as unknown as Musica;
}

describe("CardMusica (música com letra)", () => {
  it("o seletor lista o Eleven Music v2.5 e o padrão continua o Lyria 3 Pro", () => {
    render(<CardMusica musica={musica()} busy={null} anyBusy={false} />);
    expect(screen.getByRole("option", { name: "Padrão — Lyria 3 Pro" })).toBeInTheDocument();
    expect(screen.getByRole("option", { name: "Eleven Music v2.5" })).toBeInTheDocument();
    expect(screen.queryByText(/no máximo 2 minutos/)).toBeNull();
  });

  it("com letra no Eleven avisa o limite de 2 minutos e desliga a faixa inteira", () => {
    render(<CardMusica musica={musica({ musicModel: "audio-eleven-music-25", musicLyrics: "[Verse]\nolá", elevenComLetra: true })} busy={null} anyBusy={false} />);
    expect(screen.getByText(/no máximo 2 minutos/)).toBeInTheDocument();
    expect(screen.getByRole("option", { name: /Faixa inteira/ })).toBeDisabled();
  });

  it("instrumental esconde o campo de letra e a letra digitada chega ao estado", async () => {
    const m = musica();
    const { rerender } = render(<CardMusica musica={m} busy={null} anyBusy={false} />);
    await userEvent.type(screen.getByPlaceholderText(/Cole a letra/), "a");
    expect(m.setMusicLyrics).toHaveBeenCalledWith("a");
    rerender(<CardMusica musica={musica({ musicInstrumental: true })} busy={null} anyBusy={false} />);
    expect(screen.queryByPlaceholderText(/Cole a letra/)).toBeNull();
  });
});
