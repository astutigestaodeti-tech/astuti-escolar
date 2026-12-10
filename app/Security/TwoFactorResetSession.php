<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Http\Request;

/** Identificador persistente de revogação, independente do armazenamento da sessão. */
final class TwoFactorResetSession
{
    private const KEY = 'astuti.two_factor_reset_generation';

    public function bind(Request $request, User $user): void
    {
        $request->session()->put(self::KEY, $user->two_factor_reset_generation);
    }

    public function matches(Request $request, User $user): bool
    {
        $generation = $user->two_factor_reset_generation;

        return $generation === null || (is_string($request->session()->get(self::KEY))
            && hash_equals($generation, $request->session()->get(self::KEY)));
    }
}
