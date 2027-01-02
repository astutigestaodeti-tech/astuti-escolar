<?php

namespace App\Academics;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\TextoPedagogico;
use App\Models\Platform\Municipality;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\School;
use App\Security\TwoFactorSession;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AssessmentLaunchWindows
{
    public const TABLE = 'assessment_launch_windows';

    // Exclusiva das janelas de lançamento (#209). Ordem: ano, período, chave.
    public const LOCK = 729101940010209094;

    public function resolve(AcademicPeriod $period, string $school, ?string $stage): array
    {
        return $this->resolveMany($period, $school, [$stage])[$stage ?? ''];
    }

    /** Resolve no banco uma vez por tela, inclusive para turmas multietapa. */
    public function resolveMany(AcademicPeriod $period, string $school, array $stages): array
    {
        $today = today('America/Sao_Paulo')->toDateString();
        $stages = array_values(array_unique($stages, SORT_REGULAR));
        if ($stages === []) {
            $stages = [null];
        }
        $rows = DB::connection('tenant')->select(
            'SELECT g.stage, w.opens_on, w.closes_on FROM jsonb_array_elements_text(CAST(? AS jsonb)) AS g(stage)
             LEFT JOIN LATERAL assessment_launch_window_for(CAST(? AS uuid), CAST(? AS uuid), CAST(? AS uuid), g.stage::varchar) w ON true',
            [json_encode($stages, JSON_THROW_ON_ERROR), $period->school_year_id, $period->id, $school],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[$row->stage ?? ''] = self::state($period, $row->opens_on, $row->closes_on, $today);
        }

        return $result;
    }

    public static function state(AcademicPeriod $period, ?string $opens, ?string $closes, string $today): array
    {
        // Auditoria de 02/01/2027 (AU-043): sem janela configurada, não há
        // lançamento, nem excepcional, antes de o ano letivo começar (o primeiro
        // período do ano ainda não começou).
        $yearStart = $opens === null && $period->closed_at === null ? self::yearStart($period) : null;
        $notStarted = $yearStart !== null && $today < $yearStart;
        $closed = $period->closed_at !== null || $notStarted || ($opens !== null && ($today < $opens || $today > $closes));
        $format = fn (string $date): string => Carbon::parse($date, 'America/Sao_Paulo')->format('d/m');
        $label = match (true) {
            $period->closed_at !== null => 'Lançamento encerrado em '.$period->closed_at->copy()->timezone('America/Sao_Paulo')->format('d/m').'; ajuste só excepcional.',
            $notStarted => 'Lançamento bloqueado: as aulas do ano letivo começam em '.Carbon::parse($yearStart)->format('d/m/Y').'.',
            $opens === null => null,
            $today < $opens => 'Lançamento abre em '.$format($opens).'; ajuste só excepcional.',
            $today > $closes => 'Lançamento encerrado em '.$format($closes).'; ajuste só excepcional.',
            default => 'Lançamento aberto até '.$format($closes).'.',
        };

        return ['closed' => $closed, 'not_started' => $notStarted, 'label' => $label, 'warning' => ! $closed && $closes !== null
            && $closes <= Carbon::parse($today, 'America/Sao_Paulo')->addDays(3)->toDateString()];
    }

    private static function yearStart(AcademicPeriod $period): ?string
    {
        $first = AcademicPeriod::query()->where('school_year_id', $period->school_year_id)->min('starts_on');

        return $first === null ? null : Carbon::parse($first)->toDateString();
    }

    public function save(Request $request, Municipality $municipality, string $yearId, array $data): void
    {
        $actor = $request->user();
        abort_unless(app(GradeAccess::class)->isMunicipalManager($actor, $municipality)
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
        DB::connection('tenant')->transaction(function () use ($request, $municipality, $actor, $yearId, $data): void {
            $year = app(SchoolYearWriteGuard::class)->lock($yearId, allowPlanned: true);
            $period = AcademicPeriod::query()->where('school_year_id', $yearId)->lockForUpdate()->findOrFail($data['periodo']);
            $db = DB::connection('tenant');
            $db->select('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK]);
            abort_unless(app(GradeAccess::class)->isMunicipalManager($actor, $municipality)
                && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $school = $data['escola'] ?? null;
            $stage = $data['etapa'] ?? null;
            if ($school !== null) {
                School::query()->where('status', 'active')->findOrFail($school);
            }
            if ($year->start_date === null || $year->end_date === null || $data['opens_on'] < $year->start_date->toDateString()
                || $data['closes_on'] > $year->end_date->toDateString() || $data['opens_on'] > $data['closes_on']) {
                throw ValidationException::withMessages(['opens_on' => 'Informe datas em ordem, dentro do ano letivo.']);
            }
            $reason = trim($data['reason']);
            if (mb_strlen($reason) < 10 || TextoPedagogico::motivo($reason) !== null) {
                throw ValidationException::withMessages(['reason' => 'Informe motivo administrativo válido, de 10 a 500 caracteres, sem conteúdo clínico.']);
            }
            $previous = $db->table(self::TABLE)->where('school_year_id', $yearId)->where('academic_period_id', $period->id)
                ->where('school_id', $school)->where('stage_group', $stage)->orderByDesc('revision')->first();
            if ((int) $data['revision'] !== ($previous?->revision ?? 0)) {
                throw ValidationException::withMessages(['revision' => 'A janela mudou. Atualize a página.']);
            }
            $id = Str::uuid()->toString();
            $values = ['school_year_id' => $yearId, 'academic_period_id' => $period->id, 'school_id' => $school,
                'stage_group' => $stage, 'opens_on' => $data['opens_on'], 'closes_on' => $data['closes_on'],
                'revision' => ($previous?->revision ?? 0) + 1, 'previous_version_id' => $previous?->id,
                'recorded_by' => $actor->id];
            $db->table(self::TABLE)->insert(['id' => $id, ...$values, 'reason' => $reason]);
            app(AuditTrail::class)->record('tenant', 'academic.launch_window.versioned', self::TABLE, $id,
                $previous === null ? null : ['revision' => $previous->revision, 'opens_on' => $previous->opens_on, 'closes_on' => $previous->closes_on],
                [...$values, 'reason_changed' => true], role: 'municipal_manager');
        });
    }
}
