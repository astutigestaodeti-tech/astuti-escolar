<?php

namespace App\Http\Controllers;

use App\Academics\AnnualSchoolCounts;
use App\Academics\GradeAccess;
use App\Academics\SchoolYearReference;
use App\Attendance\ActiveSearchAlerts;
use App\Attendance\SchoolAbsenceAlerts;
use App\Auth\SchoolAccess;
use App\Auth\WaitlistAccess;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\StudentEnrollment;
use App\Multiprofessional\TeamAccess;
use App\Schools\TodayAtSchool;
use App\Students\RegistrationPendencies;
use App\Students\StudentSelection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class SchoolController extends Controller
{
    public function index(Request $request, SchoolAccess $access): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewAny', [School::class, $municipality]);

        $visibleSchoolIds = $access->visibleSchoolIds($request->user(), $municipality);

        // Mesmo ano de referência e mesma contagem do painel da rede (auditoria de
        // 02/01/2027: 127 aqui contra 115 no painel). Aluno conta uma vez por escola.
        $reference = SchoolYearReference::navigation(SchoolYear::query()->orderByDesc('year')->get());
        $year = $reference->year;

        $query = School::query()->where('status', 'active')
            ->select('id', 'name', 'inep_code', 'latitude', 'longitude', ...School::ADDRESS_FIELDS);

        if ($visibleSchoolIds !== null) {
            $query->whereIn('id', $visibleSchoolIds);
        }

        $schools = $query->orderBy('name')->get();
        $counts = app(AnnualSchoolCounts::class)->forSchools($schools->pluck('id'), $year);
        foreach ($schools as $unit) {
            $unit->setAttribute('active_students_count', $counts[$unit->id]['students']);
            $unit->setAttribute('classes_count', $counts[$unit->id]['classes']);
        }
        if ($request->boolean('imprimir')) {
            // Lista das escolas para ofícios e licitações: endereço, INEP, direção, alunos e turmas.
            $directors = StaffMember::query()->where('role', 'director')->where('status', 'active')
                ->whereIn('school_id', $schools->pluck('id'))->orderBy('full_name')->get(['school_id', 'full_name'])->groupBy('school_id');

            return response()->view('schools.print', [
                'municipality' => $municipality, 'schools' => $schools, 'directors' => $directors, 'year' => $year,
            ])->header('Cache-Control', 'private, no-store');
        }
        $todayRows = [];
        // A tela inicial já apresenta o trabalho diário das unidades liberadas.
        // Para gestão municipal o resumo fica no painel da rede.
        if ($visibleSchoolIds !== null) {
            $schoolYear = app(ActiveSearchAlerts::class)->year();
            $offering = app(WaitlistAccess::class)->offeringSchoolIds();
            foreach ($schools as $unit) {
                $todayRows[$unit->id] = $this->todayItems($request, $municipality, $unit, $schoolYear, null, $offering);
            }
        }

        return response()->view('schools.index', [
            'municipality' => $municipality,
            'schools' => $schools,
            'todayRows' => $todayRows,
            'schoolYear' => $year,
            'yearReference' => $reference,
            // Com uma unica Prefeitura (o caso do VPS), nao ha tela anterior
            // a esta: o botao voltar levaria de novo a selecao de rede.
            'ocultarVoltar' => $this->municipalityCount($request, $access) <= 1,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function municipalityCount(Request $request, SchoolAccess $access): int
    {
        $user = $request->user();
        $ids = Membership::query()->where('user_id', $user->id)->where('status', 'active')->distinct()->pluck('municipality_id');

        return Municipality::query()->whereIn('id', $ids)->where('status', 'active')->get()
            ->filter(fn (Municipality $municipality): bool => $access->hasMunicipalAccess($user, $municipality))
            ->count();
    }

    public function show(Request $request, string $municipio, string $escola, SchoolAbsenceAlerts $alerts, RegistrationPendencies $pendencies): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('view', [$school, $municipality]);

        // Resumo do transporte: quantos alunos com matrícula ativa usam o transporte escolar.
        // Uma matrícula por aluno (a do ano de referência), como na lista de alunos.
        $transportUsers = StudentEnrollment::query()->whereIn('id', StudentSelection::currentIds($school))
            ->where('transport_status', 'active')->distinct()->count('student_id');

        // O total da busca ativa só é calculado e exibido para quem pode gerir alunos.
        $todayReference = SchoolYearReference::current();
        $absenceAlertCount = null;
        $pendencySummary = null;
        if (Gate::allows('manageStudents', [$school, $municipality])) {
            $absenceAlertCount = $alerts->alertCount($school, $todayReference->year, today());
            $pendencySummary = $pendencies->summary($pendencies->forSchool($school));
        }

        $todayItems = $this->todayItems($request, $municipality, $school, $todayReference->year,
            $pendencySummary, app(WaitlistAccess::class)->offeringSchoolIds());

        return response()->view('schools.show', compact('municipality', 'school', 'transportUsers', 'absenceAlertCount', 'pendencySummary', 'todayItems', 'todayReference'))
            ->header('Cache-Control', 'private, no-store');
    }

    private function todayItems(Request $request, Municipality $municipality, School $school, ?SchoolYear $year, ?array $pending, array $offering): array
    {
        $user = $request->user();
        $management = Gate::allows('manageStudents', [$school, $municipality]);
        $assigned = $management ? null : app(GradeAccess::class)->assignedClassIds($user, $municipality, $school);
        $network = app(SchoolAccess::class)->managesMunicipality($user, $municipality);
        $waitlist = $management && in_array($school->id, $offering, true);
        $items = app(TodayAtSchool::class)->forSchool($school, $year, today(), $assigned, $pending, $waitlist, $network);

        // A devolutiva individual continua exclusiva da direção (ou professor da
        // turma em sua ficha). Secretaria recebe só o indicador administrativo.
        if ($management && ! $network) {
            $director = app(TeamAccess::class)->isDirector($user, $municipality, $school);
            foreach (['guidance', 'waiting'] as $type) {
                if (isset($items[$type])) {
                    $items[$type]['links'][0]['params'] = $director ? ['equipe' => $type] : [];
                    $items[$type]['links'][0]['label'] = $director ? 'Consultar fichas' : 'Consultar com a direção';
                }
            }
        }

        return $items;
    }
}
