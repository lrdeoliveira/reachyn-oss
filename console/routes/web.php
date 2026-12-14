<?php

use App\Http\Controllers\AccountPrivacyController;
use App\Models\Profile;
use App\Models\ZernioKey;
use App\Services\GenerationKeys;
use App\Services\ZernioOAuth;
use App\Services\ZernioPool;
use App\Services\ZernioService;
use App\Support\MarcaAtiva;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::get('/', function () {
    return view('welcome');
});

/**
 * Boot-fetch do engine: chaves de geração geridas no console (cifradas → em claro).
 * Máquina-a-máquina na rede interna, protegido pelo token compartilhado (ENGINE_ADMIN_TOKEN).
 */
Route::get('/internal/gen-keys', function (Request $request) {
    $token = (string) config('services.engine.admin_token');
    abort_if($token === '' || ! hash_equals($token, (string) $request->header('X-Admin-Token')), 403);

    return response()->json(app(GenerationKeys::class)->payload());
});

// Cadastro self-service (freemium): a rota de registro é provida pelo painel Filament /app
// quando services.signup.enabled (REGISTRATION_ENABLED) = true. Com a flag OFF, /app/register
// simplesmente não existe (404) — não há mais redirect manual aqui.

/**
 * SSO console → Studio: cliente logado no painel /app é redirecionado ao Studio (web)
 * com um ONE-TIME CODE (?code=) de uso único e curta validade (AUD-011). O Studio troca
 * o code pelo token efêmero via POST /api/studio/sso-exchange — o token NUNCA viaja na URL
 * (sem vazamento por Referer/histórico/logs). Substitui o "colar token" manual.
 */
Route::get('/studio-sso', function () {
    // Login do cliente vive no painel Filament (não há rota 'login' genérica).
    if (! Auth::check()) {
        return redirect()->route('filament.app.auth.login');
    }

    $base = rtrim((string) config('services.studio.url'), '/');
    abort_if($base === '', 404, 'Studio não configurado.');

    // Code aleatório de uso único (60s). O par user_id fica server-side no cache;
    // só o code opaco vai na URL — inútil após resgatado/expirado.
    $code = Str::random(48);
    Cache::put("studio_sso:{$code}", Auth::id(), now()->addSeconds(60));

    return redirect("{$base}/?code=".urlencode($code));
})->name('studio.sso');

/**
 * Logout do dashboard → encerra a sessão e volta ao login.
 * AUD-026: POST-only + CSRF (a rota web já passa pelo middleware VerifyCsrfToken). Antes
 * aceitava GET, o que permitia logout forçado via <img>/link (CSRF). Front deve usar form POST.
 */
Route::post('/logout', function (Request $request) {
    Auth::guard('web')->logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('filament.app.auth.login');
})->name('dash.logout');

/** OAuth white-label de rede social (Zernio): navegação full-page → 302 pro provedor → volta ao Studio.
 *  ?profile=<id> escolhe o PERFIL alvo (multi-perfil); sem isso, usa o perfil padrão do tenant. */
Route::get('/connect/{platform}', function (string $platform, Request $request) {
    if (! Auth::check()) {
        return redirect()->route('filament.app.auth.login');
    }
    // Navegação de página inteira: a web manda a marca ativa em ?__tenant= (não há header).
    $t = MarcaAtiva::de($request);
    abort_unless($t, 404);

    $zernio = app(ZernioService::class);
    $studio = rtrim((string) config('services.studio.url'), '/');

    // Perfil alvo: ?profile=<id> (deve ser do tenant) OU o padrão. Garante um profile Zernio nele.
    $profileId = $request->query('profile');
    $profile = $profileId
        ? Profile::where('tenant_id', $t->id)->find($profileId)
        : Profile::where('tenant_id', $t->id)->orderByDesc('is_default')->orderBy('id')->first();

    $pool = app(ZernioPool::class);
    if (! $profile) {
        // Tenant ainda sem perfil: cria a linha padrão (espelha tenants.zernio_profile_id). Se o
        // tenant já tem profile Zernio de antes, reaproveita (na conta original); senão o pool cria.
        $profile = Profile::create(['tenant_id' => $t->id, 'name' => $t->name ?: 'Principal', 'zernio_profile_id' => $t->zernio_profile_id ?: null, 'is_default' => true]);
    }
    // Garante profile no Zernio numa conta com vaga (contas Zernio múltiplas, redes grátis primeiro).
    $profile = $pool->prepararParaConectar($profile);
    $zpid = $profile->zernio_profile_id;

    // Sem teto de redes: o cliente conecta quantas quiser; a contagem é só informativa (medidor de uso).

    $url = $zernio->connectUrl($platform, $zpid, $studio.'/conexoes/ok?rede='.$platform);

    return redirect($url);
})->middleware(['throttle:20,1,connect-platform', 'publishing'])->name('connect.platform'); // AUD-019 anti-flood + gate de PUBLICAÇÃO (não geração)

/**
 * "Ativar minhas redes grátis" (2026-12-08): o cliente autoriza a conta Zernio DELE (OAuth 2.1 + PKCE)
 * e as redes dele passam a usar as 2 vagas grátis dessa conta. Ver App\Services\ZernioOAuth.
 */
Route::get('/zernio/conectar', function (Request $request, ZernioOAuth $oauth) {
    if (! Auth::check()) {
        return redirect()->route('filament.app.auth.login');
    }
    abort_unless(Auth::user()->tenant?->organization_id, 404);
    abort_unless($oauth->disponivel(), 503, 'Ativação de redes grátis indisponível no momento.');
    [$verifier, $challenge] = ZernioOAuth::pkce();
    $state = Str::random(40);
    $request->session()->put('zernio_oauth', ['state' => $state, 'verifier' => $verifier, 'org' => Auth::user()->tenant->organization_id]);

    return redirect()->away($oauth->authorizeUrl($state, $challenge));
})->middleware(['throttle:10,1,zernio-oauth', 'publishing'])->name('zernio.conectar');

Route::get('/zernio/retorno', function (Request $request, ZernioOAuth $oauth) {
    $studio = rtrim((string) config('services.studio.url'), '/').'/conexoes';
    if (! Auth::check()) {
        return redirect()->route('filament.app.auth.login');
    }
    $pedido = $request->session()->pull('zernio_oauth');
    $org = Auth::user()->tenant?->organization_id;
    // state amarra o retorno ao pedido desta sessão; iss confirma que veio do Zernio (RFC 9207).
    if (! is_array($pedido) || ! hash_equals((string) $pedido['state'], (string) $request->query('state'))
        || (int) $pedido['org'] !== (int) $org || $request->query('iss', ZernioOAuth::ISSUER) !== ZernioOAuth::ISSUER) {
        return redirect($studio.'?gratis=erro');
    }
    if ($request->query('error') || ! $request->query('code')) {
        return redirect($studio.'?gratis=cancelado');
    }
    try {
        $t = $oauth->trocarCodigo((string) $request->query('code'), (string) $pedido['verifier']);
    } catch (Throwable $e) {
        Log::warning('Zernio OAuth: troca do código falhou', ['org' => $org, 'error' => $e->getMessage()]);

        return redirect($studio.'?gratis=erro');
    }
    $workspace = $oauth->workspace($t['access_token']);
    $nome = (string) (Auth::user()->organization?->name ?: Auth::user()->tenant->name);
    // Uma conta própria por organização: religar (mesma ou outra conta) reaproveita a linha.
    $k = ZernioKey::where('organization_id', $org)->orderByDesc('id')->first() ?? new ZernioKey(['organization_id' => $org]);
    $k->fill([
        'label' => 'Conta própria — '.$nome,
        'api_key' => $t['access_token'],
        'refresh_token' => $t['refresh_token'],
        'token_expires_at' => now()->addSeconds($t['expires_in']),
        'workspace_id' => $workspace,
        'free_slots' => 2,
        'is_active' => true,
        'is_primary' => false,
    ])->save();

    return redirect($studio.'?gratis=ok');
})->middleware(['throttle:10,1,zernio-oauth'])->name('zernio.retorno');

/**
 * Canal de direitos do titular (LGPD) — "Privacidade & Meus Dados".
 * Exportar dados (art. 18, V) e excluir a conta (art. 18, VI). Autenticado (guard web).
 */
Route::middleware('auth')->group(function () {
    Route::get('/conta/privacidade', [AccountPrivacyController::class, 'index'])->name('account.privacy');
    Route::get('/conta/exportar', [AccountPrivacyController::class, 'export'])->name('account.export');
    Route::post('/conta/excluir', [AccountPrivacyController::class, 'requestDeletion'])->name('account.deletion.request');
    Route::post('/conta/excluir/cancelar', [AccountPrivacyController::class, 'cancelDeletion'])->name('account.deletion.cancel.panel');
});

// Cancelar exclusão via link do e-mail (PÚBLICA: o token é a credencial).
Route::get('/account/deletion/cancel/{token}', [AccountPrivacyController::class, 'cancelByToken'])
    ->where('token', '[A-Za-z0-9]+')->name('account.deletion.cancel');
