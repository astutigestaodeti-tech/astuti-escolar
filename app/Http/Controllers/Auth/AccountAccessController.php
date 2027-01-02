<?php

namespace App\Http\Controllers\Auth;

use App\Accounts\PoliticaDeSenha;
use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * E15: página aberta pelo link de primeiro acesso ou de nova senha. O código
 * vale uma vez, por 72 horas; ao usar, as outras sessões da conta terminam.
 */
final class AccountAccessController extends Controller
{
    public function show(string $codigo): Response
    {
        [$link, $user] = $this->valido($codigo);
        if ($link === null) {
            return $this->privado(response()->view('accounts.access-invalid', [], 410));
        }

        return $this->privado(response()->view('accounts.access', [
            'codigo' => $codigo, 'nome' => $user->name, 'email' => $user->email, 'primeiro' => $link->purpose === 'first_access',
        ]));
    }

    public function store(Request $request, string $codigo): RedirectResponse|Response
    {
        [$link, $user] = $this->valido($codigo);
        if ($link === null) {
            return $this->privado(response()->view('accounts.access-invalid', [], 410));
        }
        $request->validate([
            'password' => ['required', 'string', 'confirmed', new PoliticaDeSenha($user->name, $user->email)],
        ]);

        DB::connection('platform')->transaction(function () use ($link, $request): void {
            $locked = DB::connection('platform')->table('account_access_links')->where('id', $link->id)->lockForUpdate()->first();
            $user = User::query()->whereKey($locked->user_id)->lockForUpdate()->first();
            if ($locked->used_at !== null || $locked->revoked_at !== null || now()->greaterThan($locked->expires_at)
                || $user === null || $user->status !== 'active') {
                throw ValidationException::withMessages(['password' => 'Este link não vale mais. Peça um novo à gestão da sua Prefeitura.']);
            }
            $user->forceFill(['password' => Hash::make((string) $request->input('password')), 'remember_token' => null])->save();
            DB::connection('platform')->table('account_access_links')->where('id', $locked->id)->update(['used_at' => now(), 'updated_at' => now()]);
            // Nenhuma sessão aberta antes da troca continua valendo.
            DB::connection('platform')->table('sessions')->where('user_id', $user->id)->delete();
            app(AuditTrail::class)->record('platform', 'accounts.access_link.used', User::class, $user->id, null,
                ['link_id' => $locked->id, 'purpose' => $locked->purpose], userId: $user->id);
        });
        if (Auth::check()) {
            Auth::logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Senha criada. Entre com o seu e-mail e a nova senha.');
    }

    /** @return array{0: ?object, 1: ?User} */
    private function valido(string $codigo): array
    {
        if (preg_match('/\A[A-Za-z0-9]{48}\z/D', $codigo) !== 1) {
            return [null, null];
        }
        $link = DB::connection('platform')->table('account_access_links')->where('token_hash', hash('sha256', $codigo))->first();
        if ($link === null || $link->used_at !== null || $link->revoked_at !== null || now()->greaterThan($link->expires_at)) {
            return [null, null];
        }
        $user = User::query()->whereKey($link->user_id)->where('status', 'active')->first();

        return $user === null ? [null, null] : [$link, $user];
    }

    private function privado(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
