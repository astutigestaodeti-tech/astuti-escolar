<?php

namespace App\Educacenso;

use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentCensus;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentSpecialEducation;
use App\Models\Tenant\TransportRouteCensus;
use Illuminate\Support\Collection;

/**
 * Registros 30 e 60 de cada aluno com matrícula no recorte do Censo, com as
 * pendências. Número fixo de consultas, qualquer que seja o tamanho da rede.
 */
final class ConferenciaDeAlunos
{
    /**
     * @param  Collection<int, School>  $escolas
     * @return Collection<string, list<array{matricula: StudentEnrollment, r30: Registro30Aluno, r60: Registro60}>> por escola
     */
    public function para(Collection $escolas, SchoolYear $ano, string $dataReferencia, ?UniversoDoCenso $universo = null): Collection
    {
        $universo ??= UniversoDoCenso::para($escolas, $ano, $dataReferencia);
        $matriculas = $universo->matriculas;
        $alunos = $matriculas->pluck('student_id')->unique();
        $turmas = $universo->censos;
        $alocacoes = $universo->alocacoes;
        $censos = StudentCensus::query()->whereIn('student_id', $alunos)->get()->keyBy('student_id');
        $especiais = StudentSpecialEducation::query()->whereIn('student_id', $alunos)->get()->keyBy('student_id');
        $rotas = TransportRouteCensus::query()->whereIn('school_id', $escolas->pluck('id'))->get()
            ->keyBy(fn (TransportRouteCensus $r): string => $r->school_id.'|'.$r->route_name);

        $porEscola = $escolas->keyBy('id');
        $leiaute = Tabelas::anoMaisRecente();
        $modeloLeiaute = Leiaute::do($leiaute);

        return $matriculas->groupBy('school_id')->map(function (Collection $lista, string $escolaId) use ($porEscola, $turmas, $censos, $especiais, $rotas, $leiaute, $alocacoes, $universo, $modeloLeiaute): array {
            $escola = $porEscola[$escolaId];

            return $lista->sortBy(fn (StudentEnrollment $m): string => mb_strtolower((string) $m->student?->full_name))
                ->map(function (StudentEnrollment $m) use ($escola, $turmas, $censos, $especiais, $rotas, $leiaute, $alocacoes, $universo, $modeloLeiaute): array {
                    $alocacao = $alocacoes->get($m->id);
                    // Nunca ler a turma ou etapa atual da matrícula. Este
                    // objeto é uma projeção exclusivamente em memória.
                    $m = clone $m;
                    $m->school_class_id = $alocacao?->school_class_id;
                    $m->inep_stage_code = $alocacao?->inep_stage_code;
                    $turma = $m->school_class_id === null ? null : $turmas->get($m->school_class_id);
                    $censo = $censos->get($m->student_id);
                    $especial = $especiais->get($m->student_id);
                    $rota = $rotas->get($escola->id.'|'.trim((string) $m->transport_route));

                    $r60 = Registro60::para($escola, $m, $turma, $censo, $especial, $rota, $leiaute);
                    if ($alocacao === null) {
                        $r60->pendencias = [new Pendencia('60', 5, 'Alocação da matrícula na data de referência do Censo não comprovada.', regra: 'alocacao_censo')];
                    } elseif ($universo->turmasSemEtapaComprovada->has($m->school_class_id)) {
                        $r60->pendencias[] = new Pendencia('60', 8, 'Etapa ou tipo da turma na data de referência do Censo não comprovado.', regra: 'etapa_censo');
                    }

                    $r30 = Registro30Aluno::para($escola, $m->student, $censo, $especial, $turma, $leiaute);
                    $universo->identificadores->pessoa(InepIdentifier::STUDENT, $m->student_id, $escola, $modeloLeiaute, $r30, $r60);

                    return [
                        'matricula' => $m,
                        'r30' => $r30,
                        'r60' => $r60,
                    ];
                })->values()->all();
        });
    }
}
