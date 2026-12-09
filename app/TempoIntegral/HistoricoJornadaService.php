<?php

namespace App\TempoIntegral;

use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/** Jornada ofertada, não presença individual nem apuração oficial. */
final class HistoricoJornadaService
{
    public const VERSIONS = 'school_class_schedule_versions';

    public const INTERVALS = 'school_class_schedule_intervals';

    public const AUDIT_TYPE = 'school_class_schedule_version';

    private const DIAS = [1 => 'Segunda-feira', 2 => 'Terça-feira', 3 => 'Quarta-feira', 4 => 'Quinta-feira', 5 => 'Sexta-feira', 6 => 'Sábado', 7 => 'Domingo'];

    /**
     * Intervalos em minutos de relógio, ISO 1..7. Escopo, autoria e motivo
     * são definidos no servidor. Nenhuma outra fonte é editada aqui.
     */
    public function registrar(Request $request, string $turmaId, string $inicio, mixed $mediacao, mixed $alternancia, array $intervalos): string
    {
        $this->authenticate($request);
        abort_unless(Str::isUuid($turmaId), 404);
        $turma = SchoolClass::query()->where('status', 'active')->findOrFail($turmaId, ['id', 'school_id', 'school_year_id']);
        $this->authorize($request, $turma->school_id);
        $this->validateDate($inicio);
        if ($mediacao !== null && ! in_array($mediacao, [1, 2, 3], true)) {
            throw ValidationException::withMessages(['mediacao' => 'Informe uma mediação válida ou deixe-a desconhecida.']);
        }
        if ($alternancia !== null && ! is_bool($alternancia)) {
            throw ValidationException::withMessages(['alternancia' => 'Informe sim, não ou desconhecida para alternância.']);
        }
        $normalizados = $this->normalize($intervalos);
        $db = DB::connection('tenant');

        try {
            return $db->transaction(function () use ($db, $request, $turma, $inicio, $mediacao, $alternancia, $normalizados): string {
                // Mesma ordem do ciclo do ano: primeiro turma, depois ano,
                // só então versões. A turma serializa inclusive a primeira.
                $locked = SchoolClass::query()->where('status', 'active')->lockForUpdate()
                    ->findOrFail($turma->id, ['id', 'school_id', 'school_year_id']);
                if ($locked->school_id !== $turma->school_id || $locked->school_year_id !== $turma->school_year_id) {
                    throw ValidationException::withMessages(['turma' => 'A turma mudou de escopo. Refaça a consulta.']);
                }
                $ano = app(SchoolYearWriteGuard::class)->lock($locked->school_year_id, allowPlanned: true);
                if ($ano->start_date === null || $ano->end_date === null
                    || $inicio < $ano->start_date->toDateString() || $inicio > $ano->end_date->toDateString()) {
                    throw ValidationException::withMessages(['inicio' => 'O início da jornada deve estar dentro do ano letivo.']);
                }
                $versions = $db->table(self::VERSIONS)->where('school_class_id', $locked->id)
                    ->where('school_id', $locked->school_id)->where('school_year_id', $locked->school_year_id)
                    ->orderBy('valid_from')->orderBy('id')->lockForUpdate()
                    ->get(['id', 'mediation', 'alternance', 'valid_from', 'valid_until']);
                $open = $versions->firstWhere('valid_until', null);
                // Revalida a sessão real e o escopo inclusive para repetição.
                $actor = $this->authorize($request, $locked->school_id);
                if ($open !== null) {
                    if ($inicio < $open->valid_from) {
                        throw ValidationException::withMessages(['inicio' => 'O início não pode anteceder a versão aberta da jornada.']);
                    }
                    $old = $db->table(self::INTERVALS)->where('version_id', $open->id)
                        ->where('school_class_id', $locked->id)->orderBy('weekday')->orderBy('start_minute')
                        ->get(['weekday', 'start_minute', 'end_minute'])
                        ->map(fn (object $row): array => [
                            'weekday' => (int) $row->weekday, 'start_minute' => (int) $row->start_minute,
                            'end_minute' => (int) $row->end_minute,
                        ])->all();
                    if (($open->mediation === null ? null : (int) $open->mediation) === $mediacao
                        && ($open->alternance === null ? null : (bool) $open->alternance) === $alternancia
                        && $old === $normalizados) {
                        return $open->id;
                    }
                }
                // A primeira versão é uma declaração atual/futura, nunca
                // uma reconstrução do passado pelo cadastro censitário.
                if ($inicio < today()->toDateString()) {
                    throw ValidationException::withMessages(['inicio' => 'Não registre uma jornada nova com início anterior a hoje.']);
                }
                if ($open === null && $versions->isNotEmpty()
                    && $inicio !== $versions->max('valid_until')) {
                    throw ValidationException::withMessages(['inicio' => 'A nova vigência deve começar exatamente no fim da última versão.']);
                }

                $actor = $this->authorize($request, $locked->school_id);
                if ($open !== null && $db->table(self::VERSIONS)->where('id', $open->id)->whereNull('valid_until')
                    ->update(['valid_until' => $inicio]) !== 1) {
                    throw new LogicException('Encerramento da versão anterior não realizado sob trava.');
                }
                $id = (string) Str::uuid();
                $reason = $versions->isEmpty() ? 'registro' : 'revisao';
                $db->table(self::VERSIONS)->insert([
                    'id' => $id, 'school_class_id' => $locked->id, 'school_id' => $locked->school_id,
                    'school_year_id' => $locked->school_year_id, 'mediation' => $mediacao, 'alternance' => $alternancia,
                    'valid_from' => $inicio, 'valid_until' => null, 'recorded_by' => $actor->id,
                    'recorded_at' => now(), 'reason' => $reason,
                ]);
                if ($normalizados !== []) {
                    $db->table(self::INTERVALS)->insert(array_map(fn (array $row): array => [
                        'version_id' => $id, 'school_class_id' => $locked->id, ...$row,
                    ], $normalizados));
                }

                app(AuditTrail::class)->record('tenant', self::AUDIT_TYPE.'.registered', self::AUDIT_TYPE, $id, null, [
                    'id' => $id, 'school_class_id' => $locked->id, 'school_id' => $locked->school_id,
                    'school_year_id' => $locked->school_year_id, 'previous_version_id' => $open?->id,
                    'valid_from' => $inicio, 'previous_valid_until' => $open === null ? null : $inicio,
                    'interval_count' => count($normalizados),
                    'weekly_minutes' => array_sum(array_map(fn (array $row): int => $row['end_minute'] - $row['start_minute'], $normalizados)),
                    'reason_code' => $reason,
                ], userId: $actor->id);

                return $id;
            }, 3);
        } catch (QueryException $exception) {
            if (in_array($exception->getCode(), ['23505', '23P01'], true)
                && (str_contains($exception->getMessage(), 'schedule_version_one_open')
                    || str_contains($exception->getMessage(), 'schedule_version_no_overlap'))) {
                throw ValidationException::withMessages(['inicio' => 'Outra versão conflita com esta vigência. Refaça a consulta.']);
            }
            throw $exception;
        }
    }

    /** @return list<array{weekday: int, start_minute: int, end_minute: int}> */
    private function normalize(array $intervalos): array
    {
        if (! array_is_list($intervalos) || count($intervalos) > 2016) {
            throw ValidationException::withMessages(['intervalos' => 'Informe uma lista válida de intervalos da semana.']);
        }
        $porDia = [];
        foreach ($intervalos as $row) {
            if (! is_array($row) || ! is_int($row['weekday'] ?? null) || ! isset(self::DIAS[$row['weekday']])) {
                throw ValidationException::withMessages(['intervalos' => 'Informe o dia da semana de cada intervalo (segunda a domingo).']);
            }
            $dia = $row['weekday'];
            $inicio = $row['start_minute'] ?? null;
            $fim = $row['end_minute'] ?? null;
            if (count($row) !== 3 || ! is_int($inicio) || ! is_int($fim)
                || $inicio < 0 || $fim > 1440 || $inicio >= $fim || $inicio % 5 !== 0 || $fim % 5 !== 0) {
                throw ValidationException::withMessages(['intervalos.'.$dia => self::DIAS[$dia].': informe início e fim em minutos inteiros, de 00:00 a 24:00, em múltiplos de cinco, com fim posterior ao início.']);
            }
            $porDia[$dia][] = [$inicio, $fim];
        }
        ksort($porDia);
        $normalizados = [];
        foreach ($porDia as $dia => $pares) {
            sort($pares);
            $anterior = null;
            foreach ($pares as [$inicio, $fim]) {
                if ($anterior !== null && $inicio < $anterior) {
                    throw ValidationException::withMessages(['intervalos.'.$dia => self::DIAS[$dia].': há intervalos sobrepostos.']);
                }
                $normalizados[] = ['weekday' => $dia, 'start_minute' => $inicio, 'end_minute' => $fim];
                $anterior = $fim;
            }
        }

        return $normalizados;
    }

    private function validateDate(string $value): void
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw ValidationException::withMessages(['inicio' => 'Informe uma data de início válida.']);
        }
    }

    private function authenticate(Request $request): array
    {
        $municipality = app(TenantContext::class)->current()?->fresh();
        $user = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $user instanceof User && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403);

        return [$municipality, $user];
    }

    private function authorize(Request $request, string $schoolId): User
    {
        [$municipality, $user] = $this->authenticate($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'status']);
        Gate::forUser($user)->authorize('manageStudents', [$school, $municipality]);

        return $user;
    }
}
