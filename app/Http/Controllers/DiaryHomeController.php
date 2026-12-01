<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Auth\SchoolAccess;
use App\Models\Platform\Membership;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use App\Security\TwoFactorSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class DiaryHomeController extends Controller
{
    public function manifest(string $municipio): JsonResponse
    {
        $start = route('diary.home', ['municipio' => $municipio], absolute: false);

        return response()->json([
            'id' => $start,
            'name' => 'Astuti Diário',
            'short_name' => 'Astuti Diário',
            'lang' => 'pt-BR',
            'start_url' => $start,
            'scope' => '/m/'.$municipio.'/',
            'display' => 'standalone',
            'background_color' => '#ffffff',
            'theme_color' => '#13243b',
            'icons' => [
                ['src' => '/diario-estatico/icone-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
                ['src' => '/diario-estatico/icone-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
            ],
        ])->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'no-store');
    }

    public function index(Request $request, string $municipio, SchoolAccess $schools, GradeAccess $grades): Response|RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $user = $this->teacher($request);
        if (! app(TwoFactorSession::class)->isVerifiedWithoutBypass($request, $user)) {
            return $this->challenge($request);
        }

        $schoolIds = $schools->visibleSchoolIds($user, $municipality);
        $visible = School::query()->where('status', 'active')
            ->when($schoolIds !== null, fn ($query) => $query->whereIn('id', $schoolIds))
            ->get();
        $ids = $visible->flatMap(fn (School $school): array => $grades->assignedClassIds($user, $municipality, $school))->unique();
        $classes = SchoolClass::query()->whereIn('id', $ids)->whereIn('school_id', $visible->pluck('id'))
            ->where('status', 'active')->with(['school', 'schoolYear'])->orderBy('name')->get();
        $date = today();

        return response()->view('diary.home', compact('municipality', 'classes', 'date'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function reconfirm(Request $request, string $municipio): RedirectResponse
    {
        $user = $this->teacher($request);
        if (app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user)) {
            return redirect()->route('diary.home', ['municipio' => $municipio]);
        }

        return $this->challenge($request);
    }

    private function teacher(Request $request): User
    {
        $user = $request->user()->fresh();
        abort_unless($user !== null && $user->status === 'active' && Membership::query()
            ->where('user_id', $user->id)->where('municipality_id', $request->attributes->get('astuti.municipality')->id)
            ->where('status', 'active')->where('role', 'teacher')->exists(), 403);

        return $user;
    }

    private function challenge(Request $request): RedirectResponse
    {
        // Destino fixo no município já autorizado. Nunca aceita URL do cliente
        // nem guarda o corpo de um POST de habilitação/sincronização.
        $request->session()->put('url.intended', route('diary.home', ['municipio' => $request->route('municipio')], absolute: false));

        return redirect()->route('two-factor.challenge');
    }
}
