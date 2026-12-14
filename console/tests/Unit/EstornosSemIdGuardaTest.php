<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * GUARDA: toda chamada a `UsageService::refund()` em console/app tem de citar o débito que desfaz
 * (5º argumento, `UsageService::ultimoDebito()` do `tryConsume`). Sem ele o estorno cai no contexto,
 * que só vincula quando há um único candidato, e num lote de débitos iguais fica sem vínculo (C6).
 *
 * Parse simples: acha `usage->refund(`, `$usage->refund(` e `app(UsageService::class)->refund(`, conta os
 * argumentos de nível 0 e exige 5. Passar `null` literal só vale nas exceções justificadas abaixo.
 */
class EstornosSemIdGuardaTest extends TestCase
{
    /**
     * Exceções: "arquivo::tipo" => por que não existe débito a citar. Só vale com `null` literal.
     *
     * @var array<string,string>
     */
    private const SEM_DEBITO = [
        // 'story' é cota pura: UsageService::CREDIT_COST['story'] = 0, então o tryConsume não grava lançamento.
        'Jobs/GenerateStoryJob.php::story' => 'cota pura, sem custo em créditos (CREDIT_COST = 0)',
    ];

    /** @return array<int,array{0:string,1:int,2:array<int,string>}> arquivo, linha, argumentos */
    private function chamadas(): array
    {
        $raiz = dirname(__DIR__, 2).'/app';
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($f->getPathname());
            if (! preg_match_all('/(?:usage|\$usage|UsageService::class\))\s*->\s*refund\s*\(/', $src, $ms, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($ms[0] as [$txt, $pos]) {
                $out[] = [substr($f->getPathname(), strlen($raiz) + 1), substr_count($src, "\n", 0, $pos) + 1, $this->argumentos($src, $pos + strlen($txt))];
            }
        }

        return $out;
    }

    /** @return array<int,string> */
    private function argumentos(string $src, int $i): array
    {
        $args = [];
        $atual = '';
        $prof = 1;
        for ($n = strlen($src); $i < $n; $i++) {
            $c = $src[$i];
            if ($c === "'" || $c === '"') {
                $q = $c;
                $atual .= $c;
                for ($i++; $i < $n && $src[$i] !== $q; $i++) {
                    $atual .= $src[$i];
                    if ($src[$i] === '\\') {
                        $atual .= $src[++$i];
                    }
                }
                $atual .= $q;

                continue;
            }
            if (strpos('([{', $c) !== false) {
                $prof++;
            } elseif (strpos(')]}', $c) !== false && --$prof === 0) {
                break;
            } elseif ($c === ',' && $prof === 1) {
                $args[] = trim($atual);
                $atual = '';

                continue;
            }
            $atual .= $c;
        }
        if (trim($atual) !== '') {
            $args[] = trim($atual);
        }

        return $args;
    }

    public function test_o_varredor_enxerga_as_chamadas(): void
    {
        $this->assertGreaterThan(100, count($this->chamadas()), 'o parse deixou de achar as chamadas de refund()');
    }

    public function test_todo_refund_cita_o_debito(): void
    {
        $sem = [];
        foreach ($this->chamadas() as [$arq, $linha, $args]) {
            if (count($args) < 5) {
                $sem[] = "$arq:$linha refund() sem o id do débito (5º argumento)";

                continue;
            }
            if ($args[4] === 'null') {
                $tipo = trim($args[1], "'\"");
                if (! isset(self::SEM_DEBITO[$arq.'::'.$tipo])) {
                    $sem[] = "$arq:$linha refund() com id null sem exceção justificada";
                }
            }
        }
        $this->assertSame([], $sem, "Estorno sem id explícito do débito:\n".implode("\n", $sem));
    }
}
