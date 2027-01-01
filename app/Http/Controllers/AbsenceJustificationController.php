<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Attendance\AbsenceJustificationAccess;
use App\Attendance\AbsenceJustifications;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class AbsenceJustificationController extends Controller
{
    public function __construct(private readonly AbsenceJustificationAccess $access, private readonly AbsenceJustifications $service) {}

    public function index(Request $request, string $municipio, string $escola, string $aluno): Response
    {
        [$municipality, $school, $student, $roles] = $this->scope($request, $escola, $aluno);
        $entries = StudentEnrollment::query()->where('student_id', $student->id)->where('school_id', $school->id)
            ->whereNotNull('school_class_id')->with(['schoolYear', 'schoolClass'])->get();
        $db = DB::connection('tenant');
        $items = $db->table('absence_justifications')->where('school_id', $school->id)->where('student_id', $student->id)
            ->whereIn('student_enrollment_id', $entries->pluck('id'))->orderByDesc('received_on')->orderBy('id')->get();
        $revisions = $db->table('absence_justification_revisions')->whereIn('absence_justification_id', $items->pluck('id'))
            ->orderByDesc('version')->get()->groupBy('absence_justification_id');
        $authors = User::query()->whereIn('id', $items->pluck('received_by')->merge($revisions->flatten(1)->pluck('author_id'))->unique())->pluck('name', 'id');
        $canRegister = count(array_intersect($roles, ['school_director', 'school_secretary'])) > 0;
        $canCorrectClosed = count(array_intersect($roles, ['school_director', 'school_coordinator'])) > 0;

        return response()->view('students.absence-justifications', compact('municipality', 'school', 'student', 'entries', 'items', 'revisions', 'authors', 'canRegister', 'canCorrectClosed'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $aluno): RedirectResponse
    {
        [$municipality, $school, $student, $roles] = $this->scope($request, $escola, $aluno);
        abort_unless(count(array_intersect($roles, ['school_director', 'school_secretary'])) > 0, 403);
        $data = $request->validate([
            'enrollment' => ['required', 'uuid'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'document_type' => ['required', Rule::in(array_keys(AbsenceJustifications::TYPES))],
            'protocol' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9.\/-]*\z/'],
            'received_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:ends_on', 'before_or_equal:today'],
        ]);
        $entry = StudentEnrollment::query()->where('student_id', $student->id)->where('school_id', $school->id)
            ->whereNotNull('school_class_id')->findOrFail($data['enrollment']);
        unset($data['enrollment']);
        $this->service->register($entry, $data, (string) $request->user()->id);

        return redirect()->route('school.students.justifications.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id])
            ->with('status', 'Protocolo recebido. Aguarda conferência.');
    }

    public function decide(Request $request, string $municipio, string $escola, string $aluno, string $justificativa): RedirectResponse
    {
        [$municipality, $school, $student, $roles] = $this->scope($request, $escola, $aluno);
        abort_unless(count(array_intersect($roles, ['school_director', 'school_secretary', 'school_coordinator'])) > 0, 403);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in(['confirmed', 'refused'])],
            'refusal_reason' => ['nullable', 'required_if:status,refused', 'prohibited_if:status,confirmed', Rule::in(array_keys(AbsenceJustifications::REFUSALS))],
            'closed_reason' => ['nullable', Rule::in(array_keys(AbsenceJustifications::CLOSED))],
        ]);
        $item = DB::connection('tenant')->table('absence_justifications')->where('school_id', $school->id)->where('student_id', $student->id)
            ->where('id', $justificativa)->first();
        abort_if($item === null, 404);
        $this->service->decide($request, $item, $data, $roles);

        return redirect()->route('school.students.justifications.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id])
            ->with('status', 'Decisão registrada. Somente marcas existentes foram ajustadas.');
    }

    public function network(Request $request, string $municipio): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless(app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality), 403);
        $filters = $request->validate([
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:de'],
            'imprimir' => ['nullable', 'boolean'],
        ], ['ate.after_or_equal' => 'A data final precisa ser igual ou depois da inicial.']);
        $from = $filters['de'] ?? today()->startOfYear()->toDateString();
        $to = $filters['ate'] ?? today()->toDateString();
        $db = DB::connection('tenant');
        $latest = $db->table('absence_justification_revisions')
            ->selectRaw('DISTINCT ON (absence_justification_id) absence_justification_id, status')
            ->orderBy('absence_justification_id')->orderByDesc('version');
        // Só contagens por escola e situação: nenhum aluno, protocolo ou motivo de saúde.
        $rows = $db->table('absence_justifications as j')->join('schools as s', 's.id', '=', 'j.school_id')
            ->joinSub($latest, 'r', 'r.absence_justification_id', '=', 'j.id')
            ->whereNull('s.deleted_at')->whereBetween('j.received_on', [$from, $to])
            ->selectRaw("s.name as school, r.status, count(*) as total,
                SUM(CASE WHEN r.status = 'confirmed' THEN (j.ends_on - j.starts_on + 1) ELSE 0 END) AS dias")
            ->groupBy('s.name', 's.id', 'r.status')->orderBy('s.name')->get();
        $bySchool = $rows->groupBy('school')->map(fn ($g): array => [
            'received' => (int) $g->where('status', 'received')->sum('total'),
            'confirmed' => (int) $g->where('status', 'confirmed')->sum('total'),
            'refused' => (int) $g->where('status', 'refused')->sum('total'),
            'dias' => (int) $g->sum('dias'),
            'total' => (int) $g->sum('total'),
        ]);
        $imprimir = (bool) ($filters['imprimir'] ?? false);

        return response()->view('students.absence-justifications-network', compact('municipality', 'rows', 'bySchool', 'from', 'to', 'imprimir'))->header('Cache-Control', 'private, no-store');
    }

    private function scope(Request $request, string $schoolId, string $studentId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        $roles = $this->access->roles($request->user(), $municipality, $school);
        abort_if($roles === [], 403);
        $student = Student::query()->whereHas('enrollments', fn ($q) => $q->where('school_id', $school->id))->findOrFail($studentId);

        return [$municipality, $school, $student, $roles];
    }
}
