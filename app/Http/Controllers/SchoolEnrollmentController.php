<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearReference;
use App\Auth\TeacherClassScope;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SchoolEnrollmentController extends Controller
{
    public function index(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('view', [$school, $municipality]);

        $transfers = $request->query('situacao') === 'transferidas';
        $completed = $request->query('situacao') === 'concluidas';
        if ($transfers || $completed) {
            Gate::authorize('manageStudents', [$school, $municipality]);
        }

        $query = StudentEnrollment::query()
            ->join('students', 'students.id', '=', 'student_enrollments.student_id')
            ->join('school_years', 'school_years.id', '=', 'student_enrollments.school_year_id')
            ->select('student_enrollments.*')
            ->where('student_enrollments.school_id', $school->id)
            ->whereIn('student_enrollments.status', $transfers ? ['transferred', 'left_network'] : ($completed ? ['completed'] : ['active']))
            ->whereNull('students.deleted_at')
            ->whereNull('school_years.deleted_at')
            ->with(['student', 'schoolYear']);
        // Perfil só de professor: apenas as matrículas das turmas dele.
        $teacherScope = app(TeacherClassScope::class);
        if ($teacherScope->isTeacherOnly($request->user(), $municipality)) {
            $query->whereIn('student_enrollments.school_class_id', $teacherScope->classIds($request->user(), $municipality, $school));
        }

        // As opções têm o mesmo escopo já autorizado, sem revelar anos de outra unidade.
        $availableYears = (clone $query)
            ->reorder()
            ->select('school_years.year')
            ->distinct()
            ->orderByDesc('school_years.year')
            ->pluck('school_years.year')
            ->map(fn ($year): int => (int) $year)
            ->all();

        $validator = Validator::make($request->query(), [
            'busca' => ['nullable', 'string', 'max:120'],
            'ano_letivo' => ['nullable', Rule::in([...$availableYears, 'todos'])],
        ], [
            'busca.string' => 'Informe um nome válido para pesquisar.',
            'busca.max' => 'A busca deve conter no máximo 120 caracteres.',
            'ano_letivo.integer' => 'Escolha um ano letivo disponível para esta escola.',
            'ano_letivo.in' => 'Escolha um ano letivo disponível para esta escola.',
        ]);

        if ($validator->fails()) {
            // GET inválido precisa voltar a uma URL válida, para não prender o navegador
            // num redirecionamento repetido nem afastar a secretaria da sua escola.
            $searchTerm = $request->query('busca');
            $safeSearch = is_string($searchTerm) && mb_strlen($searchTerm) <= 120
                ? trim($searchTerm)
                : '';

            $filters = ['municipio' => $municipality->slug, 'escola' => $school->id];
            if ($transfers || $completed) {
                $filters['situacao'] = $transfers ? 'transferidas' : 'concluidas';
            }
            if ($safeSearch !== '') {
                $filters['busca'] = $safeSearch;
            }

            return redirect()->route('school.enrollments.index', $filters)
                ->withErrors($validator);
        }

        $validated = $validator->validated();
        $search = trim((string) ($validated['busca'] ?? ''));
        // A lista representa vínculos e mantém todos os anos como consulta padrão.
        $yearFilter = $validated['ano_letivo'] ?? null;
        $allYears = $yearFilter === null || $yearFilter === 'todos';
        $reference = SchoolYearReference::forYear(null);
        if ($yearFilter !== null && $yearFilter !== 'todos') {
            $reference = SchoolYearReference::forYear(SchoolYear::query()->where('year', (int) $yearFilter)->firstOrFail());
        }
        $selectedYear = $reference->year === null ? null : (int) $reference->year->year;

        if (! $allYears) {
            if ($reference->year === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('student_enrollments.school_year_id', $reference->year->id);
            }
        }

        if ($search !== '') {
            // Evita que % e _ enviados pelo usuário sejam interpretados como curingas SQL.
            $literalSearch = addcslashes($search, '\\%_');
            if ($query->getModel()->getConnection()->getDriverName() === 'pgsql') {
                $query->whereRaw('public.f_unaccent(lower(students.full_name)) LIKE public.f_unaccent(lower(?))', ['%'.$literalSearch.'%']);
            } else {
                $query->where('students.full_name', 'like', '%'.$literalSearch.'%');
            }
        }

        $enrollments = $query
            ->orderByDesc('school_years.year')
            ->orderBy('students.full_name')
            ->orderBy('student_enrollments.id')
            ->paginate($request->boolean('imprimir') ? 1000 : 25)
            ->withQueryString();
        if ($yearFilter === 'todos' || ($selectedYear !== null && in_array($selectedYear, $availableYears, true))) {
            $enrollments->appends(['ano_letivo' => $yearFilter === 'todos' ? 'todos' : $selectedYear]);
        }

        return response()->view('enrollments.index', compact('municipality', 'school', 'enrollments', 'search', 'availableYears', 'selectedYear', 'reference', 'allYears', 'transfers', 'completed'))
            ->header('Cache-Control', 'private, no-store');
    }
}
