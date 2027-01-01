<?php

namespace App\Http\Controllers;

use App\Models\Platform\Municipality;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\School;
use App\Models\Tenant\WaitlistRequest;
use App\Tenancy\TenantContext;
use App\Waitlist\StageCalculator;
use App\Waitlist\WaitlistPublication;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Lista de espera na internet, sem login (LDB art. 5º, § 1º, IV; Lei 14.851/2024, art. 3º, § 2º;
 * Lei 2.937/2019 de Santa Isabel). Só abre quando a gestão municipal liga a publicação.
 * Mostra protocolo, posição, turno, data do pedido e, se o município quiser, o nome do
 * responsável legal. Nunca mostra nome, nascimento ou critério sigiloso da criança.
 */
final class PublicWaitlistController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $municipality = $this->municipality();
        abort_if($municipality === null, 404);

        return app(TenantContext::class)->runFor($municipality, function () use ($request, $municipality): Response {
            $profile = InstitutionProfile::query()->find(1);
            abort_unless($profile !== null && $profile->waitlist_public === true, 404);
            $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
            $filters = $request->validate([
                'escola' => ['nullable', 'uuid', Rule::in($schools->pluck('id')->all())],
                'etapa' => ['nullable', Rule::in(array_keys(WaitlistRequest::STAGES))],
                'ano' => ['nullable', 'integer', 'between:2020,2100'],
            ]);
            $year = (int) ($filters['ano'] ?? app(StageCalculator::class)->cutoff()->year);
            $publication = app(WaitlistPublication::class)->forYear($schools->pluck('id')->all(), $year, $filters['escola'] ?? null, $filters['etapa'] ?? null);

            return response()->view('waitlist.public', [
                'municipality' => $municipality,
                'profile' => $profile,
                'schools' => $schools,
                'filters' => $filters,
                'groups' => $publication['groups'],
                'vacancies' => $publication['vacancies'],
                'shifts' => WaitlistPublication::SHIFTS,
                'showGuardian' => $profile->waitlist_public_guardian !== false,
                'year' => $year,
                'stages' => WaitlistRequest::STAGES,
                'criteria' => WaitlistRequest::criteria(),
            ])->header('X-Robots-Tag', 'noindex, nofollow')->header('Cache-Control', 'private, max-age=60');
        });
    }

    /** Mesma regra da verificação pública: só o município desta instalação. */
    private function municipality(): ?Municipality
    {
        $connections = config('tenancy.connections', []);
        $key = config('tenancy.deployed_db_key');
        if ((! is_string($key) || $key === '') && is_array($connections) && count($connections) === 1) {
            $key = (string) array_key_first($connections);
        }
        if (! is_string($key) || ! is_array($connections) || ! isset($connections[$key])) {
            return null;
        }

        return Municipality::query()->where('db_key', $key)->where('status', 'active')->first();
    }
}
