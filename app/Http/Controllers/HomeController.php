<?php

namespace App\Http\Controllers;

use App\AlimentacaoEscolar\AutoridadeTecnicaPnae;
use App\AlimentacaoEscolar\CozinhaAccess;
use App\Auth\SchoolAccess;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Multiprofessional\TeamAccess;
use App\PrimeiraInfancia\Access;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index(Request $request, SchoolAccess $access): View|RedirectResponse
    {
        $redes = collect();
        $teamOnlySlugs = [];
        $cozinhaRedes = [];
        $nutricaoRedes = [];
        $cadunicoRedes = [];
        $user = $request->user();

        // Não há página de apresentação: quem não entrou vai direto para o login.
        if ($user === null) {
            return redirect()->route('login');
        }

        if ($user->status === 'active') {
            $municipalityIds = Membership::query()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->distinct()
                ->pluck('municipality_id');

            $municipios = Municipality::query()
                ->whereIn('id', $municipalityIds)
                ->where('status', 'active')
                ->orderBy('legal_name')
                ->get();
            $redes = $municipios->filter(fn (Municipality $municipality) => $access->hasMunicipalAccess($user, $municipality)
                    || app(TeamAccess::class)->isTeam($user, $municipality));
            $teamOnlySlugs = $redes->reject(fn (Municipality $municipality) => $access->hasMunicipalAccess($user, $municipality))
                ->pluck('slug')->all();
            foreach ($municipios as $municipality) {
                if (app(Access::class)->role($user, $municipality) === 'social') {
                    $cadunicoRedes[] = [
                        'nome' => $municipality->legal_name,
                        'url' => route('primeira-infancia.index', ['municipio' => $municipality->slug]),
                    ];
                }
                if (app(AutoridadeTecnicaPnae::class)->hasIdentity($user, $municipality)) {
                    $nutricaoRedes[] = [
                        'nome' => $municipality->legal_name,
                        'url' => route('meals.nutritionist.index', ['municipio' => $municipality->slug]),
                    ];
                }
                $ids = app(CozinhaAccess::class)->kitchenSchoolIds($user, $municipality);
                if ($ids !== []) {
                    $cozinhaRedes[] = [
                        'nome' => $municipality->legal_name,
                        'url' => count($ids) === 1
                            ? route('school.meals.operational', ['municipio' => $municipality->slug, 'escola' => $ids[0]])
                            : route('meals.operational.units', ['municipio' => $municipality->slug]),
                    ];
                }
            }
        }

        // Cada instalação atende uma Prefeitura: com uma rede só, escolher é um clique a mais.
        if ($redes->isEmpty() && $cozinhaRedes === [] && $cadunicoRedes === [] && count($nutricaoRedes) === 1) {
            return redirect()->to($nutricaoRedes[0]['url']);
        }
        if ($redes->isEmpty() && $nutricaoRedes === [] && $cadunicoRedes === [] && count($cozinhaRedes) === 1) {
            return redirect()->to($cozinhaRedes[0]['url']);
        }
        if ($redes->isEmpty() && $cozinhaRedes === [] && $nutricaoRedes === [] && count($cadunicoRedes) === 1) {
            return redirect()->to($cadunicoRedes[0]['url']);
        }
        if ($redes->count() === 1 && $cozinhaRedes === [] && $nutricaoRedes === [] && $cadunicoRedes === []) {
            $slug = $redes->first()->slug;

            return redirect()->route(in_array($slug, $teamOnlySlugs, true) ? 'team.index' : 'schools.index', ['municipio' => $slug]);
        }

        return view('welcome', compact('redes', 'teamOnlySlugs', 'cozinhaRedes', 'nutricaoRedes', 'cadunicoRedes'));
    }
}
