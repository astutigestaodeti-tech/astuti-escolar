<?php

namespace App\Http\Controllers;

use App\Academics\EnrollmentRenewal;
use App\Audit\AuditTrail;
use App\Auth\SchoolAccess;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EnrollmentRenewalController extends Controller
{
    public function index(Request $request, string $municipio, string $escola, string $turma, EnrollmentRenewal $renewal): Response
    {
        [$municipality, $school, $class] = $this->authorizedClass($request, $escola, $turma);
        $data = $renewal->preview($class, app(SchoolAccess::class)->manageableSchoolIds($request->user(), $municipality));
        $request->session()->put('renewal.preview.'.$class->id, $data['version']);
        $data['confirmation'] = Crypt::encryptString(json_encode([
            'class' => $class->id, 'year' => $data['nextYear']?->id,
            'municipality' => $municipality->id, 'user' => $request->user()->id,
            'version' => $data['version'], 'operation' => (string) Str::uuid(),
        ], JSON_THROW_ON_ERROR));
        app(AuditTrail::class)->record('tenant', 'enrollment.renewal.viewed', SchoolClass::class, $class->id);

        return response()->view('academics.renewal', compact('municipality', 'school', 'class', 'data'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $turma, EnrollmentRenewal $renewal): RedirectResponse
    {
        [$municipality, $school, $class] = $this->authorizedClass($request, $escola, $turma);
        $input = $request->validate([
            'ano_destino' => ['required', 'uuid'],
            'destinos' => ['nullable', 'array'],
            'destinos.*' => ['nullable', 'uuid'],
            'confirmation' => ['nullable', 'string', 'max:4096'],
        ]);
        $selected = $input['destinos'] ?? [];
        foreach (array_keys($selected) as $id) {
            if (! Str::isUuid($id)) {
                throw ValidationException::withMessages(['destinos' => 'Seleção de matrículas inválida.']);
            }
        }

        // A página atual sempre envia a confirmação opaca. O fallback
        // mantém a compatibilidade dos envios diretos anteriores, e usa a
        // última prévia da sessão quando ela existe.
        $version = $request->session()->get('renewal.preview.'.$class->id);
        $operation = null;
        if (isset($input['confirmation'])) {
            try {
                $confirmation = json_decode(Crypt::decryptString($input['confirmation']), true, 512, JSON_THROW_ON_ERROR);
            } catch (DecryptException|\JsonException) {
                throw ValidationException::withMessages(['destinos' => 'Confirmação inválida. Consulte novamente.']);
            }
            if (! is_array($confirmation) || ($confirmation['class'] ?? null) !== $class->id
                || ($confirmation['year'] ?? null) !== $input['ano_destino']
                || ($confirmation['municipality'] ?? null) !== $municipality->id
                || ($confirmation['user'] ?? null) !== $request->user()->id
                || ! Str::isUuid($confirmation['operation'] ?? '')
                || ! is_string($confirmation['version'] ?? null)) {
                throw ValidationException::withMessages(['destinos' => 'Confirmação inválida. Consulte novamente.']);
            }
            $version = $confirmation['version'];
            $operation = $confirmation['operation'];
        }

        $summary = $renewal->renew($class, $selected, $input['ano_destino'], app(SchoolAccess::class)->manageableSchoolIds($request->user(), $municipality), $version, $operation);

        return redirect()->route('school.classes.renewal.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id])
            ->with('renewal_summary', $summary);
    }

    private function authorizedClass(Request $request, string $schoolId, string $classId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        Gate::authorize('manageStudents', [$school, $municipality]);
        $class = SchoolClass::query()->where('school_id', $school->id)->whereIn('status', ['active', 'completed'])
            ->whereHas('schoolYear', fn ($query) => $query->whereNull('deleted_at'))->with('schoolYear')->findOrFail($classId);

        return [$municipality, $school, $class];
    }
}
