<?php

namespace App\Http\Controllers;

use App\Models\Tenant\School;
use App\Models\Tenant\StudentEnrollment;
use App\Students\EnrollmentAdministrativeCorrection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EnrollmentAdministrativeCorrectionController extends Controller
{
    public function index(Request $request, string $municipio, string $escola): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $canCorrectDeath = Gate::allows('correctDeathEnrollment', [$school, $municipality]);
        $entries = StudentEnrollment::withTrashed()->where('school_id', $school->id)
            ->where(function (Builder $query) use ($canCorrectDeath): void {
                $query->where(fn ($archived) => $archived->whereNotNull('deleted_at')->where('status', 'active')->whereNull('ended_at'));
                if ($canCorrectDeath) {
                    $query->orWhere(fn ($death) => $death->whereNull('deleted_at')->whereIn('status', ['deceased', StudentEnrollment::CORRECTED_DEATH]));
                }
            })
            ->selectRaw('student_enrollments.*, xmin::text AS row_token')
            ->with(['student:id,full_name,deleted_at', 'schoolYear:id,year,deleted_at,status', 'schoolClass:id,school_id,school_year_id,deleted_at,status'])
            ->orderByDesc('updated_at')->orderBy('id')->paginate(25);

        return response()->view('enrollments.corrections', compact('municipality', 'school', 'entries', 'canCorrectDeath'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $matricula, EnrollmentAdministrativeCorrection $correction): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $data = $request->validate([
            'acao' => ['required', Rule::in(['restore', 'death'])],
            'versao' => ['required', 'string', 'max:40'],
            'motivo' => ['required', 'string', 'min:15', 'max:1000'],
            'confirmar' => ['required', 'accepted'],
        ]);
        if ($data['acao'] === 'death') {
            Gate::authorize('correctDeathEnrollment', [$school, $municipality]);
        }

        // O UUID nunca é resolvido fora da escola autorizada.
        $entry = StudentEnrollment::withTrashed()->where('school_id', $school->id)->findOrFail($matricula);
        if ($data['acao'] === 'death') {
            $correction->correctDeath($entry, $data['versao'], $data['motivo'], $request->user()->id);
            $message = 'Óbito corrigido administrativamente. O vínculo continua encerrado; eventual retorno exige nova matrícula.';
        } else {
            $correction->restore($entry, $data['versao'], $data['motivo'], $request->user()->id);
            $message = 'Arquivamento indevido corrigido. O vínculo original foi restaurado sem alterar sua situação ou datas.';
        }

        return redirect()->route('school.enrollments.corrections.index', ['municipio' => $municipio, 'escola' => $school->id])
            ->with('status', $message);
    }

    private function scope(Request $request, string $schoolId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        Gate::authorize('deleteEnrollment', [$school, $municipality]);

        return [$municipality, $school];
    }
}
