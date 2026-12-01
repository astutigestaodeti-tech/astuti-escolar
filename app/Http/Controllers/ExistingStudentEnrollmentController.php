<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Students\DuplicateStudents;
use App\Students\EnrollmentAdmission;
use App\Validation\Cpf;
use App\Validation\SedRa;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

final class ExistingStudentEnrollmentController extends Controller
{
    public function index(Request $request, string $municipio, string $escola): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);

        return $this->page($municipality, $school);
    }

    public function search(Request $request, string $municipio, string $escola): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);
        // POST de consulta: documentos não aparecem na URL, nem são devolvidos
        // na resposta ou gravados como old input após erro.
        $validator = Validator::make($request->only(['name', 'birth_date', 'ra', 'cpf']), [
            'name' => ['nullable', 'string', 'max:120'],
            'birth_date' => ['nullable', 'date_format:Y-m-d'],
            'ra' => ['nullable', 'string', 'max:32', new SedRa],
            'cpf' => ['nullable', 'string', 'max:20', new Cpf],
        ]);
        if ($validator->fails()) {
            return $this->page($municipality, $school, [], 'Confira os dados de identificação informados.', true);
        }
        $data = $validator->validated();
        $name = trim($data['name'] ?? '');
        $birth = $data['birth_date'] ?? null;
        $ra = $data['ra'] ?? null;
        $cpf = Cpf::normalize($data['cpf'] ?? null);
        if ($ra === null && $cpf === null && (mb_strlen($name) < 3 || $birth === null)) {
            return $this->page($municipality, $school, [], 'Informe nome completo e nascimento, ou RA ou CPF completo.', true);
        }

        $query = Student::query()->select(['id', 'full_name', 'birth_date']);
        if ($ra !== null) {
            $query->whereRaw("replace(upper(ra), '-', '') = replace(upper(?), '-', '')", [strtoupper(preg_replace('/\s+/', '', $ra) ?? '')]);
        }
        if ($cpf !== null) {
            $query->where('cpf', $cpf);
        }
        if ($name !== '') {
            $query->whereRaw(DuplicateStudents::NAME_KEY." = regexp_replace(public.f_unaccent(lower(btrim(?))), '\\s+', ' ', 'g')", [$name]);
        }
        if ($birth !== null) {
            $query->whereDate('birth_date', $birth);
        }
        $people = $query->orderBy('full_name')->orderBy('id')->limit(26)->get();
        app(AuditTrail::class)->record('tenant', 'enrollment.identity_search.viewed', School::class, $school->id);
        if ($people->count() > 25) {
            return $this->page($municipality, $school, [], 'Há muitos resultados. Refine a identificação pelo RA ou CPF.', true);
        }
        $current = DB::connection('tenant')->table('student_enrollments as e')->join('schools as s', 's.id', '=', 'e.school_id')
            ->whereIn('e.student_id', $people->pluck('id'))->where('e.status', 'active')->whereNull('e.deleted_at')->whereNull('s.deleted_at')
            ->select(['e.student_id', 's.name', 'e.status'])->distinct()->orderBy('s.name')->get()->groupBy('student_id');
        $results = $people->map(fn (Student $person): array => [
            'name' => $person->full_name,
            'birth' => $person->birth_date?->format('d/m/Y'),
            'schools' => $current->get($person->id, collect())->pluck('name')->all(),
            'confirmation' => Crypt::encryptString(json_encode([
                'student' => $person->id, 'school' => $school->id, 'municipality' => $municipality->id,
                'user' => $request->user()->id, 'operation' => (string) Str::uuid(), 'expires' => now()->addMinutes(15)->timestamp,
            ], JSON_THROW_ON_ERROR)),
        ])->all();

        return $this->page($municipality, $school, $results, null, true);
    }

    public function store(Request $request, string $municipio, string $escola): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $back = redirect()->route('school.enrollments.ingress.index', ['municipio' => $municipio, 'escola' => $escola]);
        try {
            $data = Validator::make($request->only(['confirmation', 'school_year_id', 'started_at', 'confirmar']), [
                'confirmation' => ['required', 'string', 'max:4096'],
                'school_year_id' => ['required', 'uuid'],
                'started_at' => ['required', 'date_format:Y-m-d'],
                'confirmar' => ['required', 'accepted'],
            ])->validate();
            $selection = json_decode(Crypt::decryptString($data['confirmation']), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($selection) || ($selection['school'] ?? null) !== $school->id
                || ($selection['municipality'] ?? null) !== $municipality->id || ($selection['user'] ?? null) !== $request->user()->id
                || ($selection['expires'] ?? 0) < now()->timestamp || ! Str::isUuid($selection['student'] ?? '')
                || ! Str::isUuid($selection['operation'] ?? '')) {
                throw ValidationException::withMessages(['matricula' => 'Seleção inválida ou vencida. Localize novamente o aluno.']);
            }
            $entry = app(EnrollmentAdmission::class)->existing($selection['student'], $school->id, $data['school_year_id'], $data['started_at'], $selection['operation']);
        } catch (DecryptException|JsonException) {
            return $back->withErrors(['matricula' => 'Seleção inválida ou vencida. Localize novamente o aluno.']);
        } catch (ValidationException $exception) {
            return $back->withErrors($exception->errors());
        }

        return redirect()->route('school.students.show', ['municipio' => $municipio, 'escola' => $school->id, 'aluno' => $entry->student_id])
            ->with('status', 'Matrícula registrada para o aluno existente. Confira a turma na ficha.');
    }

    private function scope(Request $request, string $schoolId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        Gate::authorize('manageStudents', [$school, $municipality]);

        return [$municipality, $school];
    }

    private function page($municipality, School $school, array $results = [], ?string $message = null, bool $searched = false): Response
    {
        $years = SchoolYear::query()->whereIn('status', ['active', 'planned'])->orderByDesc('year')->get(['id', 'year', 'start_date', 'end_date']);

        return response()->view('enrollments.ingress', compact('municipality', 'school', 'results', 'message', 'searched', 'years'))
            ->header('Cache-Control', 'private, no-store');
    }
}
