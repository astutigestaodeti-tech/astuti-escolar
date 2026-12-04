<?php

namespace App\Console\Commands;

use App\Attendance\DailyAttendancePath;
use App\Audit\AuditActor;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RepairDemoEnrollmentStarts extends Command
{
    protected $signature = 'astuti:demo-sanar-inicio-vinculos
        {--aplicar : Grava as datas elegíveis com auditoria}';

    protected $description = 'Confere datas de início ausentes dos vínculos fictícios de Monte Sereno; por padrão, somente prévia.';

    public const ACTOR_ID = 'd85a22d4-21bc-4d13-8a8e-2840e66e617f';

    public const BATCH_TYPE = 'demo_enrollment_start_repair';

    private const RULE = 'started_at = school_year.start_date; somente vínculo fictício com data nula e evidência consistente';

    private const REASONS = [
        'inconsistencia' => 'Vínculo, ano, escola, turma ou janela inconsistentes.',
        'frequencia_fora_do_ano' => 'Chamada anterior ao início ou posterior ao fim do ano.',
        'fronteira_pendente' => 'Fronteira de transferência ou origem externa pendente.',
        'frequencia_sem_vinculo' => 'Chamada sem titularidade inequívoca no vínculo.',
    ];

    public function handle(TenantContext $context, AuditActor $actor, AuditTrail $audit, DailyAttendancePath $attendance): int
    {
        $entered = false;

        try {
            if (Auth::id() !== null || ! $this->safeConfiguration()) {
                throw new RuntimeException('Contexto não autorizado.');
            }

            $municipality = $context->current() ?? Municipality::query()->where('db_key', 'monte_sereno')->sole();
            if ($municipality->slug !== 'monte-sereno'
                || $municipality->db_key !== 'monte_sereno'
                || $municipality->legal_name !== 'Prefeitura Municipal de Monte Sereno'
                || $municipality->status !== 'active'
                || ! Municipality::query()->whereKey($municipality->id)->where('slug', 'monte-sereno')
                    ->where('db_key', 'monte_sereno')->where('legal_name', $municipality->legal_name)
                    ->where('status', 'active')->exists()) {
                throw new RuntimeException('Município não autorizado.');
            }

            if (! $context->hasActive()) {
                $context->enter($municipality);
                $entered = true;
            }

            $this->assertPhysicalConnection('platform', config('database.connections.platform.database'));
            $this->assertPhysicalConnection('tenant', config('tenancy.connections.monte_sereno.database'));

            $apply = (bool) $this->option('aplicar');
            $result = $actor->runAs(self::ACTOR_ID, fn (): array => DB::connection('tenant')->transaction(
                function () use ($apply, $audit, $attendance): array {
                    $db = DB::connection('tenant');
                    if ($apply) {
                        // Operação administrativa curta, em janela sem lançamentos.
                        // Se houver concorrência, abortar sem gravar em vez de inferir datas.
                        $db->statement("SET LOCAL lock_timeout = '5s'");
                        $db->statement('LOCK TABLE student_enrollments IN SHARE ROW EXCLUSIVE MODE NOWAIT');
                        $db->statement('LOCK TABLE attendance_marks, attendance_sessions, enrollment_transfer_links, external_assessments, institution_profile, school_classes, school_years, schools, student_prior_school_years, students IN SHARE MODE NOWAIT');
                    } else {
                        $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    }

                    $profile = InstitutionProfile::query()->find(1);
                    if ($profile?->address_city !== 'Monte Sereno'
                        || $profile->cnpj !== '99999999000191'
                        || $profile->email !== 'educacao@monte-sereno.invalid') {
                        throw new RuntimeException('Identidade fictícia não comprovada.');
                    }

                    $entries = StudentEnrollment::query()->withTrashed()->whereNull('started_at')
                        ->with(['schoolYear', 'schoolClass', 'school', 'student'])->orderBy('id')->get();
                    $eligible = [];
                    $skipped = [];
                    $reasons = array_fill_keys(array_keys(self::REASONS), 0);
                    foreach ($entries as $entry) {
                        $reason = $this->skipReason($entry, $attendance);
                        if ($reason !== null) {
                            $skipped[$entry->id] = $reason;
                            $reasons[$reason]++;

                            continue;
                        }

                        $eligible[$entry->id] = $entry->schoolYear->start_date->toDateString();
                    }

                    if ($apply && $eligible !== []) {
                        foreach ($entries as $entry) {
                            if (! isset($eligible[$entry->id])) {
                                continue;
                            }

                            // HasSchoolHistory registra before/after e a autoria no mesmo banco/transação.
                            $entry->started_at = $eligible[$entry->id];
                            if (! $entry->save()) {
                                throw new RuntimeException('Gravação cancelada.');
                            }
                        }

                        $audit->record(
                            connection: 'tenant',
                            action: 'demo.enrollment_start_repaired',
                            auditableType: self::BATCH_TYPE,
                            auditableId: (string) Str::uuid(),
                            after: [
                                'regra' => self::RULE,
                                'previstos' => count($eligible),
                                'aplicados' => count($eligible),
                                'pulados' => count($skipped),
                                ...$reasons,
                            ],
                            userId: self::ACTOR_ID,
                            role: 'rotina_saneamento_ficticio',
                        );
                    }

                    return ['eligible' => $eligible, 'skipped' => $skipped, 'applied' => $apply ? count($eligible) : 0];
                },
            ));

            $this->info($apply ? 'Aplicação concluída.' : 'Prévia: nenhuma gravação.');
            foreach ($result['eligible'] as $id => $date) {
                $this->line($id.' | '.$date);
            }
            foreach ($result['skipped'] as $id => $reason) {
                $this->warn($id.' | '.self::REASONS[$reason]);
            }
            $this->info(sprintf('Previstos: %d | Aplicados: %d | Pulados: %d', count($result['eligible']), $result['applied'], count($result['skipped'])));

            return self::SUCCESS;
        } catch (Throwable) {
            // Não exibir exceções SQL, credenciais nem dados de alunos no terminal.
            $this->error('Saneamento recusado ou revertido. Confira a identidade fictícia, as conexões e a ausência de operações concorrentes. Nenhuma alteração foi confirmada.');

            return self::FAILURE;
        } finally {
            if ($entered) {
                $context->leave();
            }
        }
    }

    private function safeConfiguration(): bool
    {
        $platform = config('database.connections.platform');
        $connections = config('tenancy.connections');
        $tenant = is_array($connections) ? ($connections['monte_sereno'] ?? null) : null;
        if (! is_array($platform) || ! is_array($tenant) || count($connections) !== 1) {
            return false;
        }

        foreach ([$platform, $tenant] as $settings) {
            if (($settings['driver'] ?? null) !== 'pgsql'
                || ! empty($settings['url'])
                || ! in_array(strtolower((string) ($settings['host'] ?? '')), ['127.0.0.1', 'localhost', '::1'], true)
                || ! empty($settings['unix_socket'])) {
                return false;
            }
        }

        $platformName = $platform['database'] ?? null;
        $tenantName = $tenant['database'] ?? null;
        if (! is_string($platformName) || ! is_string($tenantName) || $platformName === $tenantName) {
            return false;
        }

        if (app()->environment('local')) {
            return $platformName === 'astuti_platform_dev' && $tenantName === 'astuti_monte_sereno_dev';
        }

        return app()->environment('testing') && getenv('TENANCY_INTEGRATION') === '1'
            && $platformName === getenv('PLATFORM_DB_DATABASE')
            && $tenantName === getenv('TENANCY_TEST_DB_B')
            && preg_match('/\A[a-z0-9_]+_test\z/D', $platformName) === 1
            && preg_match('/\A[a-z0-9_]+_test\z/D', $tenantName) === 1;
    }

    private function assertPhysicalConnection(string $connection, string $database): void
    {
        $db = DB::connection($connection);
        $actual = $db->selectOne('SELECT current_database() AS name, inet_server_addr()::text AS host, inet_server_port() AS port');
        $configured = $connection === 'tenant' ? config('tenancy.connections.monte_sereno') : config('database.connections.platform');
        if ($actual->name !== $database
            || ! in_array($actual->host, ['127.0.0.1/32', '127.0.0.1', '::1/128', '::1'], true)
            || (int) $actual->port !== (int) $configured['port']) {
            throw new RuntimeException('Conexão física não autorizada.');
        }
    }

    private function skipReason(StudentEnrollment $entry, DailyAttendancePath $attendance): ?string
    {
        $year = $entry->schoolYear;
        if ($entry->trashed() || $year === null || $year->trashed()
            || $year->start_date === null || $year->end_date === null || $year->start_date->gt($year->end_date)
            || $entry->student === null || $entry->student->trashed()
            || ! in_array($entry->status, DailyAttendancePath::STATUSES, true)) {
            return 'inconsistencia';
        }

        // Usar a data proposta apenas numa cópia em memória para conferir a janela.
        $proposed = clone $entry;
        $proposed->started_at = $year->start_date;
        if (! $attendance->validWindow($proposed)
            || ($entry->ended_at !== null && $entry->ended_at->gt($year->end_date))) {
            return 'inconsistencia';
        }

        $db = DB::connection('tenant');
        $marks = $db->table('attendance_marks as m')
            ->join('attendance_sessions as s', 's.id', '=', 'm.attendance_session_id')
            ->join('school_classes as c', 'c.id', '=', 's.school_class_id')
            ->where('m.student_id', $entry->student_id)->where('c.school_year_id', $year->id);
        if ((clone $marks)->where(fn ($query) => $query->where('s.attendance_date', '<', $year->start_date->toDateString())
            ->orWhere('s.attendance_date', '>', $year->end_date->toDateString()))->exists()) {
            return 'frequencia_fora_do_ano';
        }

        $source = $attendance->evidence($year, collect([$entry->student_id]), $year->start_date, $year->end_date);
        $chain = $source['entries']->get($entry->student_id, collect())->keyBy('id');
        if ($source['external']->contains($entry->student_id) || ! $chain->has($entry->id)) {
            return 'fronteira_pendente';
        }

        $links = $source['links'];
        // Um destino sem início não prova sua data de chegada. Nunca retroagir
        // uma transferência; apenas a raiz comprovada pode receber o início do ano.
        if ($links->where('destination_enrollment_id', $entry->id)->isNotEmpty()
            || $links->count() !== $chain->count() - 1) {
            return 'fronteira_pendente';
        }

        $visited = [];
        $current = $proposed;
        while ($current !== null) {
            if (isset($visited[$current->id]) || ! $attendance->validWindow($current)
                || $current->started_at->lt($year->start_date) || $current->started_at->gt($year->end_date)
                || ($current->ended_at !== null && $current->ended_at->gt($year->end_date))) {
                return 'fronteira_pendente';
            }
            $visited[$current->id] = true;
            $out = $links->where('source_enrollment_id', $current->id);
            if ($out->isEmpty()) {
                if ($current->status === 'transferred') {
                    return 'fronteira_pendente';
                }
                break;
            }
            if ($out->count() !== 1 || $current->status !== 'transferred') {
                return 'fronteira_pendente';
            }
            $edge = $out->first();
            $next = $chain->get($edge->destination_enrollment_id);
            if ($next === null || $current->school_id === $next->school_id
                || $current->ended_at?->toDateString() !== $edge->transfer_date
                || $next->started_at?->toDateString() !== $edge->transfer_date) {
                return 'fronteira_pendente';
            }
            $current = $next;
        }

        if (count($visited) !== $chain->count()
            || $attendance->conflictedTransferMarks($year, $chain->keys(), $year->start_date, $year->end_date) !== []) {
            return 'fronteira_pendente';
        }

        // Conferir também chamadas posteriores a hoje e turmas arquivadas,
        // que a projeção acadêmica diária não inclui necessariamente.
        foreach ($marks->distinct()->get(['s.attendance_date', 's.school_class_id']) as $mark) {
            $class = SchoolClass::query()->find($mark->school_class_id);
            if ($class === null || $attendance->academicOwners($class, Carbon::parse($mark->attendance_date), [$entry->student_id])->count() !== 1) {
                return 'frequencia_sem_vinculo';
            }
        }

        return null;
    }
}
