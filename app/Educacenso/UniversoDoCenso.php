<?php

namespace App\Educacenso;

use App\Academics\EnrollmentAllocationHistory;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCensus;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffManagerCensus;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Collection;

/**
 * Universo de vínculos na referência, sem reconstituir fatos não registrados.
 * As três conferências reutilizam a mesma seleção em lote, sem escrita.
 */
final readonly class UniversoDoCenso
{
    private function __construct(
        public Collection $matriculas,
        public Collection $alocacoes,
        public Collection $turmas,
        public Collection $censos,
        public Collection $atribuicoes,
        public Collection $servidores,
        public Collection $escolasCenso,
        public Collection $turmasSemEtapaComprovada,
        public IdentificadoresInep $identificadores,
    ) {}

    /** @param Collection<int, School> $escolas */
    public static function para(Collection $escolas, ?SchoolYear $ano, string $dataReferencia): self
    {
        $ids = $escolas->pluck('id');
        $escolasCenso = SchoolCensus::query()->whereIn('school_id', $ids)->get()->keyBy('school_id');
        $ativas = $ids->reject(fn ($id) => in_array($escolasCenso->get($id)?->operating_status, [2, 3], true));
        $matriculas = collect();
        $alocacoes = collect();
        $turmas = collect();
        $censos = collect();
        $atribuicoes = collect();
        $semEtapa = collect();
        $servidoresEscola = StaffMember::query()->whereIn('school_id', $ids)->orderBy('full_name')->orderBy('id')->get();

        if ($ano !== null) {
            // Mesmo limite exclusivo de encerramento do CensusAgeGradeUniverse.
            // Início desconhecido é candidato pendente, nunca prova de vigência.
            $matriculas = StudentEnrollment::query()->whereIn('school_id', $ativas)
                ->where('school_year_id', $ano->id)
                ->whereHas('student', fn ($q) => $q->whereNull('deleted_at'))
                ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<=', $dataReferencia))
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $dataReferencia))
                ->with('student')->get();

            $alocacoes = EnrollmentAllocationHistory::atDate($dataReferencia)
                ->where('school_year_id', $ano->id)->whereIn('school_id', $ativas)
                ->whereIn('enrollment_id', $matriculas->pluck('id'))
                ->get()->keyBy('enrollment_id')->filter(fn ($a): bool => $a->school_class_id !== null);
            // Não aceitar uma alocação como prova de vínculo sem início ou com
            // encerramento desconhecido de vínculo atualmente não ativo.
            $incertas = $matriculas->filter(fn (StudentEnrollment $m): bool => $m->started_at === null
                || ($m->status !== 'active' && $m->ended_at === null))->pluck('id');
            $alocacoes = $alocacoes->except($incertas->all());

            $candidatas = SchoolClass::query()->whereIn('school_id', $ativas)
                ->where('school_year_id', $ano->id)
                ->orderBy('name')->orderBy('id')->get();
            $porTurma = $candidatas->keyBy('id');
            $porServidor = $servidoresEscola->keyBy('id');
            // Atribuição tem fim inclusivo (contrato existente), diferente da
            // matrícula e da alocação. Não exigir status atual ativo do docente.
            $atribuicoes = ClassTeacherAssignment::query()->whereIn('school_class_id', $candidatas->pluck('id'))
                ->where('starts_on', '<=', $dataReferencia)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $dataReferencia))
                ->get()->filter(fn (ClassTeacherAssignment $a): bool => $porServidor->get($a->staff_member_id)?->school_id === $porTurma->get($a->school_class_id)?->school_id);
            $turmasComVinculo = $alocacoes->pluck('school_class_id')->merge($atribuicoes->pluck('school_class_id'))->unique()->flip();
            // Sem vigência própria da turma, manter as existentes na referência
            // que estão ativas ou têm vínculo histórico, inclusive encerradas depois.
            $turmas = $candidatas->filter(fn (SchoolClass $t): bool => $turmasComVinculo->has($t->id)
                || ($t->status === 'active' && $t->created_at !== null && $t->created_at->toDateString() <= $dataReferencia))->values();
            $idsTurmas = $turmas->pluck('id')->flip();
            $alocacoes = $alocacoes->filter(fn ($a): bool => $idsTurmas->has($a->school_class_id));
            $atribuicoes = $atribuicoes->filter(fn (ClassTeacherAssignment $a): bool => $idsTurmas->has($a->school_class_id))->values();
            $censos = SchoolClassCensus::query()->whereIn('school_class_id', $turmas->pluck('id'))->get()->keyBy('school_class_id');
            $porClasse = $alocacoes->groupBy('school_class_id');
            foreach ($turmas as $turma) {
                $snapshots = $porClasse->get($turma->id, collect())->map(fn ($a): array => [
                    $a->class_inep_stage_code === null ? null : (int) $a->class_inep_stage_code,
                    $a->class_type === null ? null : (int) $a->class_type,
                ])->uniqueStrict()->values();
                $snapshot = $snapshots->count() === 1 ? $snapshots->first() : null;
                $comprovada = $snapshot !== null && $snapshot[1] !== null
                    && (! in_array($snapshot[1], [6, 9], true) || $snapshot[0] !== null);
                if (! $comprovada) {
                    $semEtapa->put($turma->id, true);
                }
                if ($censos->has($turma->id)) {
                    // Somente etapa e tipo têm histórico no #407; outros
                    // atributos continuam cadastrais, nunca gravar este retrato.
                    $censo = clone $censos->get($turma->id);
                    $censo->inep_stage_code = $comprovada ? $snapshot[0] : null;
                    $censo->class_type = $comprovada ? $snapshot[1] : null;
                    $censos->put($turma->id, $censo);
                }
            }
        }

        // Gestão permanece pelo cadastro atual; não há intervalo de gestão.
        $docentes = $atribuicoes->pluck('staff_member_id')->flip();
        $servidores = $servidoresEscola->filter(fn (StaffMember $s): bool => ($s->status === 'active' && StaffManagerCensus::eligible($s)) || $docentes->has($s->id))->values();

        $identificadores = IdentificadoresInep::carregar($matriculas, $servidores, $turmas);

        return new self($matriculas, $alocacoes, $turmas, $censos, $atribuicoes, $servidores, $escolasCenso, $semEtapa, $identificadores);
    }
}
