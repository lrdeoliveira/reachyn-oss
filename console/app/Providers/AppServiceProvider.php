<?php

namespace App\Providers;

use App\Http\Middleware\SetCurrentTenant;
use App\Http\Responses\LoginResponse;
use App\Support\Audit;
use App\Support\DebitosDoContexto;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Pós-login do painel cliente → Studio (raiz /, a Pesquisa), não o painel Filament /app.
        $this->app->bind(
            \Filament\Auth\Http\Responses\Contracts\LoginResponse::class,
            LoginResponse::class,
        );

        // Débitos criados neste processo, para ligar cada estorno ao débito que ele desfaz (B5).
        $this->app->singleton(DebitosDoContexto::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Carimbo de envio em todo job: é o que deixa o cancelamento de geração atingir só o que foi
        // enviado ANTES do clique em cancelar (App\Support\CancelaGeracao).
        // Também leva os ids dos débitos feitos até aqui: o job estorna citando o débito original.
        Queue::createPayloadUsing(function () {
            $debitos = app(DebitosDoContexto::class)->ids();

            return ['enviadoEm' => microtime(true)] + ($debitos !== [] ? ['debitos' => $debitos] : []);
        });
        $chaveDoJob = fn ($job): string => (string) spl_object_id($job);
        Event::listen(JobProcessing::class, fn ($e) => app(DebitosDoContexto::class)
            ->iniciarJob($chaveDoJob($e->job), (array) ($e->job->payload()['debitos'] ?? [])));
        foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $fim) {
            Event::listen($fim, fn ($e) => app(DebitosDoContexto::class)->encerrarJob($chaveDoJob($e->job)));
        }

        // Limite COMPARTILHADO das rotas de texto por IA (`throttle:texto-ia`), além do limite
        // próprio de cada rota: sem ele, somar 20 rotas a 30/min dava 600 chamadas pagas por minuto.
        // Por minuto conta o usuário; por hora conta a organização inteira (todas as marcas).
        // As chaves levam prefixo próprio: duas regras com a mesma chave dividiriam o contador.
        RateLimiter::for('texto-ia', function (Request $request) {
            $user = $request->user();
            $quem = $user ? 'u'.$user->getKey() : 'ip'.$request->ip();
            $org = $user?->organization_id ? 'o'.$user->organization_id : $quem;

            return [
                Limit::perMinute(max(1, (int) config('texto_ia.limite.por_minuto', 40)))->by('min:'.$quem),
                Limit::perHour(max(1, (int) config('texto_ia.limite.por_hora', 600)))->by('hora:'.$org),
            ];
        });

        // Atrás do Traefik (TLS no proxy): força https em TODAS as URLs geradas
        // (asset/url/route), senão assets como o favicon saem em http → mixed-content.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Reply-To global (opcional): o envio é transacional e as respostas dos usuários caem na
        // caixa definida em MAIL_REPLY_TO. Vazio = sem Reply-To.
        if (filled(config('mail.reply_to_address'))) {
            Mail::alwaysReplyTo((string) config('mail.reply_to_address'), (string) config('mail.from.name', 'Reachyn'));
        }

        Event::listen(Authenticated::class, function (): void {
            SetCurrentTenant::sync();
        });

        Event::listen(Login::class, function (Login $e): void {
            Audit::log('auth.login.success', ['guard' => $e->guard, 'auth_user_id' => $e->user?->getAuthIdentifier()]);
        });
        Event::listen(Failed::class, function (Failed $e): void {
            // NUNCA logar a senha: registramos só o e-mail tentado (credentials['email']).
            Audit::log('auth.login.failed', ['guard' => $e->guard, 'email' => $e->credentials['email'] ?? null]);
        });
        Event::listen(Lockout::class, function (Lockout $e): void {
            Audit::log('auth.login.lockout', ['ip' => $e->request->ip(), 'email' => $e->request->input('email')]);
        });
    }
}
