<?php

namespace App\Attendance;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\SchoolYear;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Evidência mensal do Presença, exclusivamente das chamadas efetivas.
 * Serviço interno: o chamador deve fornecer escolas já autorizadas do tenant.
 * Não apura cobertura de calendário nem a frequência oficial por carga horária.
 */
final class ProjecaoTemporalPresenca
{
    /**
     * @param  list<string>  $escolas
     * @return Collection<string, list<array>> linhas numéricas por escola e vínculo
     */
    public function para(array $escolas, SchoolYear $ano, int $mes): Collection
    {
        if ($mes < 1 || $mes > 12) {
            throw new InvalidArgumentException('Mês inválido.');
        }
        if ($escolas === [] || $ano->start_date === null || $ano->end_date === null) {
            return collect();
        }
        $inicioMes = CarbonImmutable::create($ano->year, $mes, 1);
        $inicio = max($inicioMes->toDateString(), $ano->start_date->toDateString());
        $fim = min($inicioMes->endOfMonth()->toDateString(), $ano->end_date->toDateString(), today()->toDateString());
        if ($inicio > $fim) {
            return collect();
        }

        $db = DB::connection('tenant');
        // Selecionar alunos de qualquer vínculo local que intercepte o mês,
        // inclusive sem turma ou sem histórico. Nunca ler a turma atual.
        $base = $db->table('student_enrollments as e')
            ->join('students as p', 'p.id', '=', 'e.student_id')
            ->where('e.school_year_id', $ano->id)
            ->whereNull('e.deleted_at')->whereNull('p.deleted_at')
            ->whereIn('e.status', DailyAttendancePath::STATUSES)
            ->where(fn (Builder $q) => $q->whereNull('e.started_at')->orWhere('e.started_at', '<=', $fim))
            ->where(fn (Builder $q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>=', $inicio));
        $alunos = (clone $base)->whereIn('e.school_id', $escolas)->select('e.student_id')->distinct();
        // As outras escolas do mesmo aluno são necessárias exclusivamente
        // para conferir fronteiras. Seus vínculos nunca saem do escopo pedido.
        $vinculos = (clone $base)->whereIn('e.student_id', clone $alunos);
        $ids = (clone $vinculos)->select('e.id');
        $entradas = (clone $vinculos)->orderBy('e.id')
            ->get(['e.id', 'e.student_id', 'e.school_id', 'e.status', 'e.started_at', 'e.ended_at']);
        $alocacoes = $db->table(EnrollmentAllocationHistory::TABLE)
            ->where('school_year_id', $ano->id)->whereIn('enrollment_id', clone $ids)
            ->where('valid_from', '<=', $fim)
            ->where(fn (Builder $q) => $q->whereNull('valid_until')
                ->orWhere(fn (Builder $q) => $q->where('valid_until', '>', $inicio)->whereColumn('valid_until', '>', 'valid_from')))
            ->get(['enrollment_id', 'school_id', 'school_class_id', 'valid_from', 'valid_until'])->groupBy('enrollment_id');
        $elos = $db->table('enrollment_transfer_links')
            ->whereIn('source_enrollment_id', clone $ids)->whereIn('destination_enrollment_id', clone $ids)
            ->whereBetween('transfer_date', [$inicio, $fim])
            ->get(['source_enrollment_id', 'destination_enrollment_id', 'transfer_date'])->groupBy('transfer_date');
        $marcas = $db->table('attendance_marks as m')
            ->join('attendance_sessions as s', 's.id', '=', 'm.attendance_session_id')
            ->join('school_classes as c', 'c.id', '=', 's.school_class_id')
            ->where('c.school_year_id', $ano->id)->whereIn('m.student_id', clone $alunos)
            ->whereBetween('s.attendance_date', [$inicio, $fim])
            ->orderBy('s.attendance_date')->orderBy('m.id')
            ->get(['m.student_id', 'm.status', 's.attendance_date as dia', 's.school_class_id', 'c.school_id'])
            ->groupBy('student_id');

        $resultado = [];
        foreach ($entradas->groupBy('student_id') as $aluno => $vinculosAluno) {
            $linhas = [];
            foreach ($vinculosAluno as $vinculo) {
                if (in_array($vinculo->school_id, $escolas, true)) {
                    $linhas[$vinculo->id] = [
                        'aluno' => $aluno, 'matricula' => $vinculo->id,
                        'dias_com_chamada' => 0, 'presencas' => 0, 'faltas' => 0, 'justificadas' => 0,
                        'ausencias' => 0, 'percentual' => null, 'pendencias' => [],
                    ];
                }
            }
            $porDia = $marcas->get($aluno, collect())->groupBy('dia');
            for ($data = CarbonImmutable::parse($inicio); $data->toDateString() <= $fim; $data = $data->addDay()) {
                $dia = $data->toDateString();
                $vigentes = $vinculosAluno->filter(fn (object $e): bool => ($e->started_at === null || $e->started_at <= $dia)
                    && ($e->ended_at === null || $e->ended_at >= $dia))->values();
                if ($vigentes->isEmpty()) {
                    // Uma marca fora de toda janela de matrícula não pertence
                    // ao mês de responsabilidade de nenhum dos vínculos.
                    continue;
                }
                $diarias = $porDia->get($dia, collect());
                $motivo = $this->projetarDia($vigentes, $alocacoes, $elos->get($dia, collect()), $diarias, $dia, $linhas);
                if ($motivo !== null) {
                    foreach ($vigentes as $vinculo) {
                        if (isset($linhas[$vinculo->id])) {
                            $linhas[$vinculo->id]['pendencias'][] = ['dia' => $dia, 'motivo' => $motivo];
                        }
                    }
                }
            }

            foreach ($vinculosAluno as $vinculo) {
                if (! isset($linhas[$vinculo->id])) {
                    continue;
                }
                $linha = $linhas[$vinculo->id];
                $linha['ausencias'] = $linha['faltas'] + $linha['justificadas'];
                // Dias incontroversos são evidência parcial útil, mas nunca
                // declarar percentual de um mês com pendência de titularidade.
                if ($linha['dias_com_chamada'] > 0 && $linha['pendencias'] === []) {
                    $linha['percentual'] = intdiv(100 * $linha['presencas'], $linha['dias_com_chamada']);
                }
                $resultado[$vinculo->school_id][] = $linha;
            }
        }

        return collect($resultado);
    }

    /**
     * Fotografia de um único corte para N04. Reutiliza a resolução de
     * fronteiras e marcas do Presença, sem calcular o mês nem seu percentual.
     * Candidatos são IDs mínimos de vínculos previamente autorizados.
     * Resultado interno, nunca entregar esta lista à tela ou auditoria.
     */
    public function evidenciaNoCorte(SchoolYear $ano, Collection $candidatos, string $dia): array
    {
        if ($candidatos->isEmpty()) {
            return [];
        }
        $db = DB::connection('tenant');
        $pessoas = $candidatos->pluck('pessoa')->unique()->values();
        $pessoasJson = json_encode($pessoas->all(), JSON_THROW_ON_ERROR);
        $entradas = $db->table('student_enrollments as e')
            ->where('e.school_year_id', $ano->id)->whereRaw('e.student_id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [$pessoasJson])
            ->whereNull('e.deleted_at')->whereIn('e.status', DailyAttendancePath::STATUSES)
            ->where(fn (Builder $q) => $q->whereNull('e.started_at')->orWhere('e.started_at', '<=', $dia))
            ->where(fn (Builder $q) => $q->whereNull('e.ended_at')->orWhere('e.ended_at', '>=', $dia))
            ->get(['e.id', 'e.student_id', 'e.school_id', 'e.status', 'e.started_at', 'e.ended_at']);
        $ids = json_encode($entradas->pluck('id')->all(), JSON_THROW_ON_ERROR);
        $alocacoes = $db->table(EnrollmentAllocationHistory::TABLE)
            ->where('school_year_id', $ano->id)->whereRaw('enrollment_id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [$ids])
            ->where('valid_from', '<=', $dia)
            ->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $dia))
            ->get(['enrollment_id', 'school_id', 'school_class_id', 'valid_from', 'valid_until'])->groupBy('enrollment_id');
        $elos = $db->table('enrollment_transfer_links')
            ->whereRaw('source_enrollment_id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [$ids])
            ->whereRaw('destination_enrollment_id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [$ids])->where('transfer_date', $dia)
            ->get(['source_enrollment_id', 'destination_enrollment_id', 'transfer_date']);
        $marcas = $db->table('attendance_marks as m')->join('attendance_sessions as s', 's.id', '=', 'm.attendance_session_id')
            ->join('school_classes as c', 'c.id', '=', 's.school_class_id')
            ->where('c.school_year_id', $ano->id)->whereRaw('m.student_id IN (SELECT CAST(value AS uuid) FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [$pessoasJson])
            ->where('s.attendance_date', $dia)
            ->get(['m.student_id', 'm.status', 's.school_class_id', 'c.school_id'])->groupBy('student_id');
        $porPessoa = $entradas->groupBy('student_id');
        $r = [];
        foreach ($candidatos as $candidato) {
            $id = $candidato->matricula;
            if (isset($r[$id])) {
                continue;
            }
            $vigentes = $porPessoa->get($candidato->pessoa, collect());
            $local = $vigentes->firstWhere('id', $id);
            $linhas = [$id => ['dias_com_chamada' => 0, 'presencas' => 0, 'faltas' => 0, 'justificadas' => 0]];
            $titularidade = $local !== null && ($local->ended_at === null || $local->ended_at > $dia)
                && $this->naData($alocacoes, $local, $dia)->count() === 1
                && $this->naData($alocacoes, $local, $dia)->first()->school_class_id === $candidato->turma_comprovada
                && $this->projetarDia($vigentes, $alocacoes, $elos, collect(), $dia, $linhas) === null;
            $marca = $titularidade && $this->projetarDia($vigentes, $alocacoes, $elos,
                $marcas->get($candidato->pessoa, collect()), $dia, $linhas) === null
                && $linhas[$id]['dias_com_chamada'] === 1;
            $r[$id] = ['titularidade' => $titularidade, 'marca' => $marca];
        }

        return $r;
    }

    /** Uma única marca efetiva e uma única alocação comprovada por aluno/dia. */
    private function projetarDia(Collection $vigentes, Collection $alocacoes, Collection $elos, Collection $marcas, string $dia, array &$linhas): ?string
    {
        foreach ($vigentes as $vinculo) {
            if ($vinculo->started_at === null || ($vinculo->status === 'active') !== ($vinculo->ended_at === null)
                || ($vinculo->ended_at !== null && $vinculo->ended_at < $vinculo->started_at)) {
                return 'janela_invalida';
            }
        }
        if ($marcas->count() > 1) {
            return $marcas->pluck('school_id')->unique()->count() > 1 ? 'fronteira_com_duas_escolas' : 'marcas_duplicadas';
        }

        // Janelas da matrícula são inclusivas na fronteira de transferência.
        // As alocações, ao contrário, são semiabertas. Um elo válido explica
        // somente essa sobreposição de um dia: origem já fechada, destino
        // deve ter alocação comprovada. Não atribuir marca da origem ao destino.
        $responsavel = $vigentes->first();
        if ($vigentes->count() > 1) {
            $origem = $vigentes->first(fn (object $e): bool => $e->status === 'transferred' && $e->ended_at === $dia);
            $destino = $origem === null ? null : $vigentes->first(fn (object $e): bool => $e->id !== $origem->id && $e->started_at === $dia);
            if ($vigentes->count() !== 2 || $origem === null || $destino === null || $origem->school_id === $destino->school_id
                || ! $elos->contains(fn (object $elo): bool => $elo->source_enrollment_id === $origem->id && $elo->destination_enrollment_id === $destino->id)) {
                return 'vinculos_sobrepostos_sem_elo';
            }
            if ($this->naData($alocacoes, $origem, $dia)->isNotEmpty()) {
                return 'fronteira_com_alocacoes_sobrepostas';
            }
            $responsavel = $destino;
        }

        $historico = $this->naData($alocacoes, $responsavel, $dia);
        if ($historico->count() !== 1) {
            return 'alocacao_nao_comprovada';
        }
        $alocacao = $historico->first();
        if ($alocacao->school_class_id === null) {
            return 'turma_nula';
        }
        if ($marcas->isEmpty()) {
            return null;
        }
        $marca = $marcas->first();
        if ($marca->school_id !== $responsavel->school_id || $marca->school_class_id !== $alocacao->school_class_id) {
            return 'marca_sem_alocacao_comprovada';
        }
        $campo = match ($marca->status) {
            'present' => 'presencas',
            'absent' => 'faltas',
            'justified' => 'justificadas',
            default => null,
        };
        if ($campo === null) {
            return 'marca_invalida';
        }
        if (isset($linhas[$responsavel->id])) {
            $linhas[$responsavel->id]['dias_com_chamada']++;
            $linhas[$responsavel->id][$campo]++;
        }

        return null;
    }

    private function naData(Collection $alocacoes, object $vinculo, string $dia): Collection
    {
        return $alocacoes->get($vinculo->id, collect())->filter(fn (object $a): bool => $a->school_id === $vinculo->school_id
            && $a->valid_from <= $dia && ($a->valid_until === null || $a->valid_until > $dia));
    }
}
