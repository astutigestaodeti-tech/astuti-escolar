<?php

namespace App\AlimentacaoEscolar;

use App\Academics\EnrollmentAllocationHistory;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class LeituraOperacionalCozinha
{
    public const AUDIT_TYPE = 'meal_orientation_operational';

    private const ACTIONS = [
        1 => 'Evitar',
        2 => 'Substituição aprovada',
        3 => 'Prevenção de contato cruzado',
        4 => 'Consistência ou textura',
    ];

    public function consultar(Request $request, string $escola): array
    {
        [$municipality, $actor, $school] = $this->authorize($request, $escola);
        $date = today('America/Sao_Paulo')->toDateString();
        $db = DB::connection('tenant');
        // Uma instrução SQL: a lista e as colisões usam o mesmo snapshot.
        // O cadastro nominal inteiro e os dados clínicos nunca são materializados.
        $items = $db->table('student_meal_orientations as orientation')
            ->join('student_meal_orientation_items as item', function ($join): void {
                $join->on('item.orientation_id', '=', 'orientation.id')
                    ->on('item.enrollment_id', '=', 'orientation.enrollment_id')
                    ->on('item.school_id', '=', 'orientation.school_id')
                    ->on('item.school_year_id', '=', 'orientation.school_year_id');
            })
            ->join('meal_orientation_catalog as catalog', function ($join): void {
                $join->on('catalog.catalog_version', '=', 'item.catalog_version')->on('catalog.code', '=', 'item.code');
            })
            ->join('meal_orientation_catalog_versions as version', 'version.catalog_version', '=', 'catalog.catalog_version')
            ->where('orientation.school_id', $escola)->where('orientation.status', 'confirmed')
            ->where('orientation.valid_from', '<=', $date)
            ->where(fn ($query) => $query->whereNull('orientation.valid_until')->orWhere('orientation.valid_until', '>', $date))
            ->where('version.status', 'published')
            ->select(['orientation.enrollment_id', 'orientation.school_id', 'orientation.school_year_id',
                'catalog.action_kind', 'catalog.operational_label']);
        $allocations = EnrollmentAllocationHistory::atDate($date)
            ->where('school_id', $escola)->select(['enrollment_id', 'school_id', 'school_year_id', 'school_class_id']);
        $rows = $db->table('student_enrollments as enrollment')
            ->join('students as student', 'student.id', '=', 'enrollment.student_id')
            ->join('school_years as year', 'year.id', '=', 'enrollment.school_year_id')
            ->leftJoinSub($allocations, 'allocation', function ($join): void {
                $join->on('allocation.enrollment_id', '=', 'enrollment.id')
                    ->on('allocation.school_id', '=', 'enrollment.school_id')
                    ->on('allocation.school_year_id', '=', 'enrollment.school_year_id');
            })
            ->leftJoin('school_classes as class', function ($join): void {
                $join->on('class.id', '=', 'allocation.school_class_id')
                    ->on('class.school_id', '=', 'enrollment.school_id')->on('class.school_year_id', '=', 'enrollment.school_year_id')
                    ->where('class.status', 'active')->whereNull('class.deleted_at');
            })
            ->leftJoinSub($items, 'operational', function ($join): void {
                $join->on('operational.enrollment_id', '=', 'enrollment.id')
                    ->on('operational.school_id', '=', 'enrollment.school_id')
                    ->on('operational.school_year_id', '=', 'enrollment.school_year_id');
            })
            ->where('enrollment.school_id', $escola)->where('enrollment.status', 'active')
            ->whereNotNull('enrollment.started_at')->where('enrollment.started_at', '<=', $date)
            ->whereNull('enrollment.ended_at')->whereNull('enrollment.deleted_at')->whereNull('student.deleted_at')
            ->where('year.status', 'active')->whereNull('year.deleted_at')
            ->where('year.start_date', '<=', $date)->where('year.end_date', '>=', $date)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('enrollment_transfer_links as transfer')
                ->whereColumn('transfer.source_enrollment_id', 'enrollment.id'))
            ->selectRaw("regexp_replace(btrim(student.full_name), '[[:space:]]+.*$', '') AS first_name")
            ->selectRaw("CASE WHEN btrim(student.full_name) ~ '[[:space:]]' THEN regexp_replace(btrim(student.full_name), '^.*[[:space:]]+', '') ELSE '' END AS last_name")
            ->addSelect(['enrollment.id as enrollment_id', 'student.id as student_id', 'class.id as class_id', 'class.name as class_name',
                'operational.action_kind', 'operational.operational_label'])
            ->orderBy('class.name')->orderBy('first_name')->orderBy('last_name')->orderBy('enrollment.id')
            ->orderBy('operational.action_kind')->orderBy('operational.operational_label')->get();

        $roster = [];
        $collisions = [];
        foreach ($rows as $row) {
            if (! isset($roster[$row->enrollment_id])) {
                $first = $row->first_name;
                $last = $row->last_name;
                $initial = mb_substr($last, 0, 1);
                $short = $first.($initial === '' ? '' : ' '.mb_strtoupper($initial).'.');
                // Considerar também colegas sem orientação. IDs só internos,
                // para não contar itens repetidos como alunos homônimos.
                $key = ($row->class_id ?? 'sem-turma').'|'.mb_strtolower($short);
                $collisions[$key][$row->student_id] = true;
                $roster[$row->enrollment_id] = [
                    'student' => $row->student_id, 'key' => $key, 'short' => $short,
                    'expanded' => $first.($last === '' ? '' : ' '.$last),
                    'turma' => $row->class_name ?? 'Turma a confirmar com a direção', 'itens' => [],
                ];
            }
            if ($row->action_kind !== null) {
                $type = self::ACTIONS[(int) $row->action_kind];
                $roster[$row->enrollment_id]['itens'][] = ['acao' => $type, 'rotulo' => $row->operational_label];
            }
        }
        $result = [];
        $students = [];
        foreach ($roster as $row) {
            if ($row['itens'] === []) {
                continue;
            }
            $ambiguous = count($collisions[$row['key']]) > 1;
            $result[] = [
                'nome' => $ambiguous ? $row['expanded'] : $row['short'],
                'turma' => $row['turma'], 'identificacao_ambigua' => $ambiguous, 'itens' => $row['itens'],
            ];
            $students[$row['student']] = true;
        }

        [$current, $user, $currentSchool] = $this->authorize($request, $escola);
        abort_unless($current->id === $municipality->id && $current->db_key === $municipality->db_key
            && $user->id === $actor->id && $currentSchool->name === $school->name
            && today('America/Sao_Paulo')->toDateString() === $date, 403);
        app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.viewed', self::AUDIT_TYPE, $escola, null, [
            'school_id' => $escola, 'data' => $date, 'quantidade' => count($students),
        ], userId: $actor->id);

        return [
            'escola' => $school->name, 'data' => $date, 'emitido' => now('America/Sao_Paulo')->format('d/m/Y H:i'),
            'alunos' => $result,
        ];
    }

    /** Prazo da confirmação real, nunca renovado pela consulta. */
    public function remainingSeconds(Request $request): int
    {
        return max(0, TwoFactorSession::RECENT_MAX_AGE_SECONDS
            - (now()->getTimestamp() - (int) $request->session()->get('astuti.two_factor.verified_at')));
    }

    private function authorize(Request $request, string $schoolId): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $user instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);
        abort_unless(Str::isUuid($schoolId), 404);
        abort_unless(app(CozinhaAccess::class)->mayRead($user, $municipality, $schoolId), 403);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'name', 'status']);
        Gate::forUser($user)->authorize('viewMealOrientationOperational', [$school, $municipality]);

        return [$municipality, $user, $school];
    }
}
