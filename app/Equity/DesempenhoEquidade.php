<?php

namespace App\Equity;

use App\Attendance\AttendanceReview;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentFinalResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Contagens e médias internas por vínculo comprovado na referência.
 * O chamador fornece somente escolas autorizadas do tenant.
 * Não é indicador oficial nem saída pronta para divulgação.
 */
final class DesempenhoEquidade
{
    public function __construct(private readonly UniversoTemporalEquidade $universo) {}

    /** @param  list<string>  $escolas */
    public function para(array $escolas, SchoolYear $ano, string $dataReferencia): array
    {
        $resultado = [
            'ano_letivo' => $ano->year,
            'referencia' => $dataReferencia,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $this->universo->referenciaDisponivel($ano, $dataReferencia),
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'rotulo' => 'Contagens e médias internas: não divulgar em tela ou PDF sem projeção de divulgação.',
            'escolas' => [],
        ];
        if (! $resultado['disponivel'] || $escolas === []) {
            return $resultado;
        }

        $db = DB::connection('tenant');
        if ($db->transactionLevel() > 0) {
            return $this->agregar($escolas, $ano, $dataReferencia, $resultado);
        }

        return $db->transaction(function () use ($db, $escolas, $ano, $dataReferencia, $resultado): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->agregar($escolas, $ano, $dataReferencia, $resultado);
        });
    }

    private function agregar(array $escolas, SchoolYear $ano, string $data, array $resultado): array
    {
        $candidatos = $this->universo->vinculosNaReferencia($escolas, $ano, $data);
        $linhas = $candidatos->flatMap(fn (Collection $linhas): array => $linhas->all());
        $atributos = $this->universo->recortesParaVinculos($escolas, $ano, $linhas->pluck('matricula')->all());
        $ids = $linhas->whereNull('pendencia')->pluck('matricula')->values()->all();
        $limite = CarbonImmutable::parse($data)->addDay()->startOfDay()->toDateTimeString();
        $medias = $this->medias($ids, $ano, $data, $limite);
        $finais = $this->finais($ids, $ano, $limite);

        foreach ($candidatos as $escola => $vinculos) {
            $total = $this->contagensVazias();
            $grupos = $this->gruposVazios();
            foreach ($vinculos as $vinculo) {
                $id = $vinculo['matricula'];
                $atributo = $atributos->get($id);
                if ($atributo === null || $atributo['escola'] !== $escola) {
                    throw new LogicException('Universo de desempenho e recortes de equidade divergentes.');
                }

                $media = $medias->get($id);
                $final = $finais->get($id);
                $this->somar($total, $vinculo, $media, $final);
                foreach ($atributo['recortes'] as $dimensao => $grupo) {
                    $this->somar($grupos[$dimensao][$grupo], $vinculo, $media, $final);
                }
                if (in_array($atributo['recortes']['raca'], ['preta', 'parda', 'indigena'], true)) {
                    $this->somar($grupos['raca_agregada_ppi']['ppi'], $vinculo, $media, $final);
                }
            }

            foreach ($grupos as &$dimensao) {
                foreach ($dimensao as &$grupo) {
                    $this->finalizar($grupo);
                }
                unset($grupo);
            }
            unset($dimensao);
            $this->finalizar($total);
            $resultado['escolas'][$escola] = ['total' => $total, 'recortes' => $grupos];
        }
        ksort($resultado['escolas']);

        return $resultado;
    }

    /**
     * Registros do próprio vínculo, escola e ano, inclusive turmas anteriores
     * desse vínculo. Não transportar notas de outra matrícula/escola.
     */
    private function registros(string $tabela, array $ids, SchoolYear $ano): Builder
    {
        return DB::connection('tenant')->table($tabela.' as registro')
            ->join('student_enrollments as e', 'e.id', '=', 'registro.student_enrollment_id')
            ->join('school_classes as c', function (JoinClause $join): void {
                $join->on('c.id', '=', 'registro.school_class_id')
                    ->on('c.school_id', '=', 'e.school_id')
                    ->on('c.school_year_id', '=', 'e.school_year_id');
            })
            ->where('e.school_year_id', $ano->id)->whereNull('e.deleted_at')
            ->whereRaw('e.id IN (SELECT value::uuid FROM jsonb_array_elements_text(CAST(? AS jsonb)))', [
                json_encode($ids, JSON_THROW_ON_ERROR),
            ]);
    }

    private function medias(array $ids, SchoolYear $ano, string $data, string $limite): Collection
    {
        // Somente GradeEntry numérica efetivamente lançada. Pareceres,
        // conceitos, tentativas e equivalências não viram notas inventadas.
        // Não reconstruir nota de referência quando a linha foi editada
        // posteriormente. Preservar a pendência, não imputar zero.
        $componentes = $this->registros('grade_entries', $ids, $ano)
            ->join('academic_periods as p', 'p.id', '=', 'registro.academic_period_id')
            ->where('p.school_year_id', $ano->id)->where('p.starts_on', '<=', $data)
            ->where(fn (Builder $q) => $q->whereNull('registro.created_at')->orWhere('registro.created_at', '<', $limite))
            ->groupBy('e.id', 'registro.curricular_component_id')
            ->select('e.id as vinculo')
            ->selectRaw('AVG(CASE WHEN registro.created_at IS NOT NULL AND registro.updated_at < ? THEN registro.grade END) AS media', [$limite])
            ->selectRaw('MAX(CASE WHEN registro.created_at IS NULL OR registro.updated_at IS NULL OR registro.updated_at >= ? THEN 1 ELSE 0 END) AS pendencia', [$limite])
            ->get()->groupBy('vinculo');

        return $componentes->map(function (Collection $notas): array {
            $medias = $notas->whereNotNull('media')->pluck('media');

            return [
                'media' => $medias->isEmpty() ? null : round($medias->avg(), 1),
                'pendencia' => $notas->contains(fn (object $nota): bool => (int) $nota->pendencia === 1),
            ];
        });
    }

    private function finais(array $ids, SchoolYear $ano, string $limite): Collection
    {
        return $this->registros('student_final_results', $ids, $ano)
            ->whereNotNull('registro.confirmed_by')->whereNotNull('registro.confirmed_at')
            ->where('registro.confirmed_at', '<', $limite)
            ->select('e.id as vinculo', 'registro.result', 'registro.school_class_id')
            ->selectRaw('CAST(registro.assessment_needs_review AS integer) AS revisao')
            ->selectRaw(<<<'SQL'
                CAST(EXISTS (
                    SELECT 1 FROM audit_logs review
                    WHERE review.auditable_type = ? AND review.action = ?
                      AND review.auditable_id = CAST(registro.id AS text)
                ) AS integer) AS revisao_alocacao
                SQL, [StudentFinalResult::class, AttendanceReview::ALLOCATION_RESULT])
            ->get()->keyBy('vinculo');
    }

    private function gruposVazios(): array
    {
        $grupos = [];
        foreach (UniversoTemporalEquidade::RECORTES as $dimensao => $categorias) {
            foreach ($categorias as $categoria) {
                $grupos[$dimensao][$categoria] = $this->contagensVazias();
            }
        }
        $grupos['raca_agregada_ppi']['ppi'] = $this->contagensVazias();

        return $grupos;
    }

    private function contagensVazias(): array
    {
        return [
            'candidatos' => 0,
            'vigentes' => 0,
            'pendencias_universo' => 0,
            'vinculos_com_pendencia' => 0,
            'vinculos_com_nota' => 0,
            'vinculos_sem_nota' => 0,
            'soma_medias' => 0.0,
            'media_notas' => null,
            'pendencias_notas' => 0,
            'aprovados' => 0,
            'retidos' => 0,
            'outros' => 0,
            'sem_resultado_confirmado' => 0,
            'resultados_em_revisao' => 0,
            'taxa_aprovacao' => null,
            'taxa_retencao' => null,
        ];
    }

    private function somar(array &$grupo, array $vinculo, ?array $media, ?object $final): void
    {
        $grupo['candidatos']++;
        if ($vinculo['pendencia'] !== null) {
            $grupo['pendencias_universo']++;
            $grupo['vinculos_com_pendencia']++;

            return;
        }

        $grupo['vigentes']++;
        if (($media['media'] ?? null) === null) {
            $grupo['vinculos_sem_nota']++;
        } else {
            $grupo['vinculos_com_nota']++;
            $grupo['soma_medias'] += $media['media'];
        }

        $pendenciaNotas = $media['pendencia'] ?? false;
        $grupo['pendencias_notas'] += (int) $pendenciaNotas;
        // Preservar decisão humana registrada mesmo quando pede revisão,
        // mas não apurar taxa enquanto a revisão estiver pendente.
        $revisao = $final !== null && ((int) $final->revisao === 1
            || ($final->school_class_id !== $vinculo['turma'] && (int) $final->revisao_alocacao === 1));
        $grupo['resultados_em_revisao'] += (int) $revisao;
        $grupo['vinculos_com_pendencia'] += (int) ($pendenciaNotas || $revisao);
        $campo = match ($final?->result) {
            null => 'sem_resultado_confirmado',
            'aprovado' => 'aprovados',
            'retido' => 'retidos',
            default => 'outros',
        };
        $grupo[$campo]++;
    }

    private function finalizar(array &$grupo): void
    {
        $grupo['soma_medias'] = round($grupo['soma_medias'], 1);
        if ($grupo['vinculos_com_nota'] > 0) {
            $grupo['media_notas'] = round($grupo['soma_medias'] / $grupo['vinculos_com_nota'], 1);
        }

        if ($grupo['vigentes'] > 0 && $grupo['vinculos_com_pendencia'] === 0 && $grupo['sem_resultado_confirmado'] === 0) {
            // Taxas internas dos vínculos, não taxas oficiais de rendimento.
            $grupo['taxa_aprovacao'] = round(100 * $grupo['aprovados'] / $grupo['vigentes'], 1);
            $grupo['taxa_retencao'] = round(100 * $grupo['retidos'] / $grupo['vigentes'], 1);
        }
    }
}
