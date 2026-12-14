<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * S2 (PLANO-UX-INTERFACE): envio de avisos por e-mail com OPT-OUT por usuário e THROTTLE
 * por chave — defaults conservadores pra nunca virar spam (job longo pronto = 1 por projeto;
 * créditos/trial = 1 por semana via cache).
 *
 * Chaves de aviso (users.notify_prefs JSON; ausente = ligado):
 *   generation_ready · approvals_digest · credits_low · trial_ending · piloto_aprovar
 */
class Notifier
{
    /**
     * Envia o mailable pra todos os usuários da organização que não desligaram a chave.
     * $throttleKey (opcional) suprime reenvio pelo TTL — ex.: 'credits_low:org:2' por 7 dias.
     * $quem (opcional) restringe os destinatários (ex.: só operadores, para avisos de telas
     * que o cliente comum não abre — revisão 6, 2026-12-13).
     *
     * @param  (callable(User): bool)|null  $quem
     * @return int quantos e-mails foram enfileirados (0 = nenhum, inclusive se a janela suprimiu)
     */
    public function send(Organization $org, string $key, Mailable $mailable, ?string $throttleKey = null, int $ttlSeconds = 0, ?callable $quem = null): int
    {
        if ($throttleKey !== null && $ttlSeconds > 0 && $this->naJanela($throttleKey)) {
            return 0; // já avisado dentro da janela
        }
        $queued = 0;
        foreach ($org->users as $u) {
            if ($quem !== null && ! $quem($u)) {
                continue; // fora do público deste aviso
            }
            $prefs = (array) ($u->notify_prefs ?? []);
            if (($prefs[$key] ?? true) === false) {
                continue; // opt-out explícito
            }
            if (trim((string) $u->email) === '') {
                continue;
            }
            try {
                // ⚠️ clone OBRIGATÓRIO: PendingMail::fill() MUTA o mailable e setAddress() APPENDA —
                // sem clone, o 2º usuário da org receberia To:[u1,u2], o 3º To:[u1,u2,u3]
                // (duplicatas + vazamento de e-mail entre colegas).
                Mail::to($u->email)->queue(clone $mailable);
                $queued++;
            } catch (\Throwable $e) {
                Log::warning('Notifier: falha ao enfileirar e-mail', ['user' => $u->id, 'key' => $key, 'err' => $e->getMessage()]);
            }
        }
        // Throttle marcado SÓ depois de enfileirar de verdade — falha total não "queima" a janela.
        if ($queued > 0 && $throttleKey !== null && $ttlSeconds > 0) {
            Cache::put('notify:'.$throttleKey, 1, $ttlSeconds);
        }

        return $queued;
    }

    /** A janela de silêncio desta chave ainda está aberta? */
    public function naJanela(string $throttleKey): bool
    {
        return Cache::has('notify:'.$throttleKey);
    }
}
