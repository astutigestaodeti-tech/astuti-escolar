<?php

namespace App\Academics;

use App\Models\Platform\Municipality;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SchoolTranscriptBuilder
{
    public function __construct(
        private readonly TranscriptAcademicSources $sources,
        private readonly YearEndResults $results,
    ) {}

    private function enrollments(Student $student): Collection
    {
        return StudentEnrollment::query()->where('student_id', $student->id)
            ->with(['school', 'schoolYear', 'schoolClass'])->get();
    }

    public function stage(StudentEnrollment $entry): array
    {
        $classCode = $entry->schoolClass === null ? null : AssessmentStage::classCode($entry->schoolClass);
        $code = AssessmentStage::enrollmentCode($classCode, $entry);
        if ($code === null) {
            return ['state' => 'pending', 'label' => 'Etapa Inep não informada', 'code' => null];
        }
        $group = AssessmentStage::group($code);

        if (in_array($group, ['early', 'late'], true)) {
            $number = $code === 41 ? 9 : $code - 13;

            return ['state' => 'included', 'label' => $number.'º ano do Ensino Fundamental', 'code' => $code];
        }
        if ($group === 'eja' && in_array($code, [69, 70, 72, 73], true)) {
            return ['state' => 'included', 'label' => 'EJA - Ensino Fundamental ('.match ($code) {
                69 => 'anos iniciais',
                70 => 'anos finais',
                72 => 'multietapas',
                73 => 'FIC integrado',
            }.')', 'code' => $code];
        }
        if ($group === 'infant' || in_array($code, [25, 26, 27, 28, 29, 35, 36, 37, 38, 39, 40, 64, 67, 68, 71, 74, 75], true)) {
            return ['state' => 'excluded', 'label' => '', 'code' => $code];
        }

        return ['state' => 'pending', 'label' => 'Etapa Inep não identificada', 'code' => $code];
    }

    /** Só uma cadeia comprovada permite escolher a matrícula terminal. */
    private function ordered(Collection $entries): ?Collection
    {
        if ($entries->count() <= 1) {
            return $entries->values();
        }

        $byId = $entries->keyBy('id');
        $links = DB::connection('tenant')->table('enrollment_transfer_links')
            ->whereIn('source_enrollment_id', $byId->keys())
            ->whereIn('destination_enrollment_id', $byId->keys())->get();
        if ($links->count() !== $entries->count() - 1) {
            return null;
        }
        $out = $links->keyBy('source_enrollment_id');
        $roots = $entries->whereNotIn('id', $links->pluck('destination_enrollment_id'));
        if ($roots->count() !== 1) {
            return null;
        }
        $ordered = collect();
        $current = $roots->first();
        while ($current !== null) {
            if ($ordered->contains('id', $current->id)) {
                return null;
            }
            $ordered->push($current);
            $link = $out->get($current->id);
            if ($link === null) {
                break;
            }
            $next = $byId->get($link->destination_enrollment_id);
            if ($next === null || $current->status !== 'transferred'
                || $current->student_id !== $next->student_id
                || $current->school_year_id !== $next->school_year_id
                || $current->school_id === $next->school_id
                || $current->ended_at?->toDateString() !== $link->transfer_date
                || $next->started_at?->toDateString() !== $link->transfer_date
                || ($current->started_at !== null && $current->started_at->gt($current->ended_at))
                || ($next->ended_at !== null && $next->ended_at->lt($next->started_at))) {
                return null;
            }
            $current = $next;
        }

        return $ordered->count() === $entries->count() ? $ordered : null;
    }

    private function issuerEnrollments(Student $student): Collection
    {
        return $this->enrollments($student)
            ->filter(fn (StudentEnrollment $entry): bool => $entry->schoolYear->status !== 'planned');
    }

    public function latestEnrollment(Student $student): ?StudentEnrollment
    {
        $entries = $this->issuerEnrollments($student);
        $latest = $entries->max(fn (StudentEnrollment $entry): int => (int) $entry->schoolYear->year);
        $ordered = $this->ordered($entries->filter(fn (StudentEnrollment $entry): bool => (int) $entry->schoolYear->year === $latest));

        return $ordered?->last();
    }

    public function latestYear(Student $student): ?int
    {
        return $this->issuerEnrollments($student)->max(fn (StudentEnrollment $entry): int => (int) $entry->schoolYear->year);
    }

    /** Serializa fechamento e reabertura com a leitura das fontes da emissão. */
    public function lockSources(Student $student): void
    {
        $entries = $this->enrollments($student);
        $classIds = $entries->pluck('school_class_id')->filter()->unique()->sort()->values();
        $yearIds = $entries->pluck('school_year_id')->unique()->sort()->values();
        SchoolClass::query()->withTrashed()->whereIn('id', $classIds)->orderBy('id')->sharedLock()->get();
        SchoolYear::query()->withTrashed()->whereIn('id', $yearIds)->orderBy('id')->sharedLock()->get();
        ClassYearClosure::query()->whereIn('school_class_id', $classIds)->orderBy('school_class_id')->sharedLock()->get();
    }

    private function segment(StudentEnrollment $entry): array
    {
        $stage = $this->stage($entry);

        return [
            'school' => $entry->school->name,
            'school_id' => $entry->school_id,
            'enrollment_id' => $entry->id,
            'stage' => $stage['label'],
            'inep_stage_code' => $stage['code'],
            'started_at' => $entry->started_at?->toDateString(),
            'ended_at' => $entry->ended_at?->toDateString(),
            'status' => YearEndResults::EXIT_LABELS[$entry->status] ?? 'Ativa',
            'grades' => [],
        ];
    }

    /**
     * A escola anterior recebe apenas os próprios vínculos. Anos manuais,
     * sem escola registradora no schema legado, ficam com a escola emissora.
     */
    public function forStudent(Student $student, Municipality $municipality, ?string $onlySchool = null, ?User $actor = null, ?School $documentSchool = null): array
    {
        $enrollments = $this->enrollments($student);
        $network = $enrollments->filter(fn (StudentEnrollment $entry): bool => $this->stage($entry)['state'] !== 'excluded')
            ->groupBy(fn (StudentEnrollment $entry): int => (int) $entry->schoolYear->year);
        $years = [];
        $preview = [];
        $inProgress = [];
        $warnings = [];

        foreach ($network as $year => $allEntries) {
            $entries = $onlySchool === null ? $allEntries : $allEntries->where('school_id', $onlySchool)->values();
            if ($entries->isEmpty()) {
                continue;
            }

            // Valida a cadeia inteira, mas não devolve segmentos de outras
            // escolas na consulta de uma unidade que não é a última.
            $chain = $this->ordered($allEntries);
            $ordered = $onlySchool === null ? $chain : $chain?->where('school_id', $onlySchool)->values();
            $terminal = $ordered?->last();
            $segments = ($ordered ?? $entries->sortBy('started_at')->values())->map(fn (StudentEnrollment $entry): array => $this->segment($entry))->all();
            $row = [
                'year' => (int) $year,
                'stage' => implode(' / ', array_unique(array_column($segments, 'stage'))),
                'school' => implode(' / ', array_unique(array_column($segments, 'school'))),
                'city' => $municipality->legal_name,
                'state' => config('academics.municipality_state') ?: null,
                'result' => null,
                'frequency' => null,
                'grades' => [],
                'source' => 'rede',
                'segments' => $segments,
                'situation' => 'Pendente',
            ];

            if ($ordered === null) {
                $warnings[$year][] = 'Vínculos sem ligação de transferência comprovada. Confira o percurso.';
            }
            if ($entries->contains(fn (StudentEnrollment $entry): bool => $this->stage($entry)['state'] === 'pending')) {
                $warnings[$year][] = 'Turma ou matrícula sem código Inep válido para identificar a etapa.';
            }
            if ($terminal !== null && ! isset($warnings[$year])) {
                $exit = YearEndResults::EXIT_LABELS[$terminal->status] ?? null;
                if ($exit !== null && $terminal->status !== 'completed') {
                    // Situação do vínculo não é decisão acadêmica anual.
                    $row['situation'] = $exit;
                    if ($terminal->status === 'transferred' && $chain?->last()?->id === $terminal->id) {
                        $warnings[$year][] = 'Transferência sem matrícula de destino comprovada.';
                    }
                } elseif ($terminal->schoolClass === null) {
                    $warnings[$year][] = 'Matrícula sem turma vinculada para conferir o fechamento anual.';
                } else {
                    $data = $this->results->forClass($terminal->schoolClass, false);
                    $record = $data['records']->firstWhere('enrollment.id', $terminal->id);
                    $confirmed = $record['confirmed'] ?? null;
                    if ($data['closure']->closed_at === null && $terminal->status === 'active'
                        && ! ($record['needsReview'] ?? false) && $data['closure']->reopened_at === null
                        && $terminal->schoolYear->end_date->gte(today())) {
                        $row['situation'] = 'Cursando';
                        $inProgress[$year] = (int) $year;
                    } elseif ($data['closure']->closed_at === null || ! $data['allPeriodsClosed']
                        || $confirmed === null || $record['needsReview']
                        || $confirmed->confirmed_at === null || $confirmed->confirmed_at->gt($data['closure']->closed_at)
                        || ! in_array($confirmed->result, ['aprovado', 'retido', 'acompanhado'], true)) {
                        $warnings[$year][] = 'Resultado anual sem fechamento confirmado ou a revisar: notas, recuperação ou política divergentes.';
                    } else {
                        $row['result'] = $confirmed->result;
                        $row['situation'] = 'Concluído';
                        foreach ($ordered as $index => $entry) {
                            if ($entry->schoolClass === null) {
                                $warnings[$year][] = 'Segmento sem turma vinculada.';

                                continue;
                            }
                            $sourceData = $entry->id === $terminal->id ? $data : $this->results->forClass($entry->schoolClass, false);
                            $sourceRecord = $sourceData['records']->firstWhere('enrollment.id', $entry->id);
                            if ($sourceData['closure']->closed_at === null || $sourceRecord === null
                                || $sourceRecord['needsReview'] || ! $sourceData['allPeriodsClosed']) {
                                $warnings[$year][] = 'Segmento de origem sem fechamento ou a revisar. Confira antes de emitir.';

                                continue;
                            }
                            $academic = $this->sources->segment($entry, $sourceRecord, $sourceData['periods'], $row['segments'][$index]['inep_stage_code']);
                            $warnings[$year] = array_merge($warnings[$year] ?? [], $academic['warnings']);
                            unset($academic['warnings']);
                            $row['segments'][$index] = array_merge($row['segments'][$index], $academic);
                        }
                        if (collect($row['segments'])->every(fn (array $segment): bool => array_key_exists('components', $segment))) {
                            // A fronteira dupla usa os mesmos avisos impeditivos
                            // da frequência diária, sem mudar as regras de emissão.
                            $frequency = $this->sources->frequency($ordered, $row['segments'][count($segments) - 1]['policy'] ?? []);
                            $warnings[$year] = array_merge($warnings[$year] ?? [], $frequency['warnings']);
                            unset($frequency['warnings']);
                            $row['frequency'] = $frequency['frequency'];
                            $row['frequency_source'] = $frequency;
                            $last = $row['segments'][count($segments) - 1];
                            $row['grades'] = $last['grades'];
                            $row['workload_hours'] = $last['matrix']['total_hours'] ?? null;
                            $row['assessment_policy'] = $last['policy'];
                            // Uma matriz anual não é multiplicada pelo número de escolas.
                            if (collect($row['segments'])->pluck('matrix.id')->unique()->count() !== 1) {
                                $row['workload_hours'] = null;
                                $warnings[$year][] = 'Matrizes anuais distintas no percurso; carga consolidada exige conferência.';
                            }
                        }
                        if (($warnings[$year] ?? []) === []) {
                            unset($warnings[$year]);
                        }
                        $row['assessment_policy_id'] = $record['policy_id'];
                        $row['assessment_input_hash'] = $record['input_hash'];
                        $row['final_result_id'] = $confirmed->id;
                    }
                }
            }

            // Complemento informativo, fora dos avisos impeditivos e do hash anual.
            if ($actor !== null && $documentSchool !== null) {
                $reference = $terminal ?? $entries->sortBy('started_at')->last();
                if ($reference !== null && in_array(AssessmentStage::group($this->stage($reference)['code']), ['late', 'eja'], true)) {
                    $components = collect($row['segments'])->last()['components'] ?? [];
                    if ($components === []) {
                        $code = $this->stage($reference)['code'];
                        $components = app(CurriculumMatrices::class)->current($reference->school_year_id, $code)?->components ?? [];
                    }
                    $periods = AcademicPeriod::query()->where('school_year_id', $reference->school_year_id)->orderBy('number')->get();
                    $frequency = app(ComponentAttendance::class)->forDocument($actor, $municipality, $documentSchool, $reference, $periods,
                        array_column($components, 'name', 'component_id'), true);
                    if ($frequency !== null) {
                        $row['component_frequency'] = $frequency;
                    }
                }
            }

            if (isset($warnings[$year])) {
                if ($row['result'] === null) {
                    $row['segments'] = $segments;
                }
                $row['situation'] = 'Pendente';
                // Não esconde a existência de um vínculo em curso, mesmo
                // quando falta etapa ou ligação comprovada com outro segmento.
                if ($entries->contains(fn (StudentEnrollment $entry): bool => $entry->status === 'active'
                    && $entry->schoolYear->end_date->gte(today())
                    && ($entry->school_class_id === null || ClassYearClosure::query()->find($entry->school_class_id)?->closed_at === null))) {
                    $row['situation'] = 'Cursando (pendente)';
                    $inProgress[$year] = (int) $year;
                }
                // #388: o ano academicamente concluído permanece listado,
                // ainda que sua frequência esteja pendente. A emissão segue
                // bloqueada pelos avisos existentes, não pela ausência do ano.
                if ($row['result'] !== null && isset($row['frequency_source'])
                    && collect($warnings[$year])->every(fn (string $warning): bool => str_starts_with($warning, TranscriptAcademicSources::BOUNDARY_WARNING_PREFIX))) {
                    $years[$year] = $row;
                }
            } elseif ($row['result'] !== null || in_array($row['situation'], YearEndResults::EXIT_LABELS, true)) {
                $years[$year] = $row;
            }
            $preview[$year] = $row;
        }

        $previous = $onlySchool === null
            ? StudentPriorSchoolYear::query()->where('student_id', $student->id)->with('revisions')->orderBy('school_year')->get()
            : collect();
        $archived = $onlySchool === null
            ? StudentPriorSchoolYear::onlyTrashed()->where('student_id', $student->id)->with('revisions')->orderBy('school_year')->get()
            : collect();
        foreach ($previous as $item) {
            $year = (int) $item->school_year;
            if ($enrollments->contains(fn (StudentEnrollment $entry): bool => (int) $entry->schoolYear->year === $year)) {
                $warnings[$year][] = 'Ano anterior digitado coincide com vínculo da rede. Resolva a sobreposição antes de emitir.';
                unset($years[$year]);

                continue;
            }
            $preview[$year] = [
                'year' => $year,
                'stage' => $item->school_stage,
                'school' => $item->school_name,
                'city' => $item->city,
                'state' => $item->state,
                'result' => $item->result,
                'frequency' => $item->attendance_percent === null ? null : (float) $item->attendance_percent,
                'grades' => $item->component_grades ?? [],
                'source' => 'anterior',
                'situation' => $item->confirmed_at === null ? 'Anterior (pendente)' : 'Anterior',
                'academic_sources_version' => 1,
                'prior_school_year_id' => $item->id,
                'revision_number' => $item->revision_number,
                'source_type' => $item->source_type,
                'source_reference' => $item->source_reference,
                'source_archive_id' => $item->source_archive_id,
                'original_scale' => $item->original_scale,
                'workload_hours' => $item->workload_hours === null ? null : (float) $item->workload_hours,
                'confirmed_at' => $item->confirmed_at?->toIso8601String(),
            ];
            if ($item->confirmed_at === null) {
                $warnings[$year][] = 'Ano anterior sem conferência expressa da direção. Confira a origem antes de emitir.';
            } else {
                $years[$year] = $preview[$year];
            }
        }

        ksort($years);
        ksort($preview);
        ksort($inProgress);
        ksort($warnings);

        return [
            'years' => array_values($years),
            'previewYears' => array_values($preview),
            'previous' => $previous,
            'archivedPrevious' => $archived,
            'warnings' => $warnings,
            'inProgress' => array_values($inProgress),
            'inProgressRows' => array_values(array_intersect_key($preview, $inProgress)),
        ];
    }
}
