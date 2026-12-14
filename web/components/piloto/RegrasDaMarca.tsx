"use client";

// 📝 As regras do canal fora do piloto: carrega as notas da marca e mostra a mesma lista da
// página do piloto. Valem em roteiro, texto de post, história e carrossel.

import { useEffect, useState } from "react";
import { sfetch } from "@/lib/api";
import { AprendizadosDoPiloto } from "./AprendizadosDoPiloto";
import type { Aprendizado } from "./tipos";

const ROTA = "/api/canal/aprendizados";

export function RegrasDaMarca() {
  const [notas, setNotas] = useState<Aprendizado[] | null>(null);
  useEffect(() => {
    void sfetch(ROTA).then((r) => (r.ok ? r.json() : null)).then((d) => setNotas(Array.isArray(d?.aprendizados) ? d.aprendizados : [])).catch(() => setNotas([]));
  }, []);
  if (notas === null) return null;
  return <AprendizadosDoPiloto rota={ROTA} inicial={notas} titulo="Regras do canal" />;
}
