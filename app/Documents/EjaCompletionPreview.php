<?php

namespace App\Documents;

use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentPriorSchoolYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EjaCompletionPreview
{
    public const DECISIONS = [
        'reconhecida' => 'Conclusão reconhecida',
        'nao_reconhecida' => 'Conclusão não reconhecida',
    ];

    public const REASONS = [
        'integralizacao_confirmada' => 'Integralização curricular confirmada',
        'carga_insuficiente' => 'Carga horária insuficiente',
        'evidencia_pendente' => 'Evidência acadêmica pendente',
        'revisao_academica' => 'Revisão acadêmica necessária',
    ];

    public const AREAS = [
        'linguagens' => 'Linguagens',
        'matematica' => 'Matemática',
        'ciencias_natureza' => 'Ciências da Natureza',
        'ciencias_humanas' => 'Ciências Humanas',
    ];

    public function __construct(
        private readonly EjaCompletionEvidence $evidence,
    ) {}

    /**
     * A etapa é determinada pelo código da turma.
     * O código individual pode ser nulo em turma homogênea.
     */
    public function entries(School $school): Builder
    {
        return StudentEnrollment::query()
            ->where('student_enrollments.school_id', $school->id)
            ->whereIn('student_enrollments.status', ['active', 'completed'])
            ->where(function (Builder $query): void {
                $query->whereNull('student_enrollments.inep_stage_code')
                    ->orWhere('student_enrollments.inep_stage_code', 70);
            })
            ->whereHas('student', fn ($query) => $query->whereNull('deleted_at'))
            ->whereHas('schoolYear', fn ($query) => $query->where('status', '<>', 'planned'))
            ->whereHas('schoolClass', fn ($query) => $query
                ->whereColumn('school_classes.school_id', 'student_enrollments.school_id')
                ->whereColumn('school_classes.school_year_id', 'student_enrollments.school_year_id'))
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('school_class_census')
                    ->whereColumn(
                        'school_class_census.school_class_id',
                        'student_enrollments.school_class_id'
                    )
                    ->where('inep_stage_code', 70);
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('class_year_closures')
                    ->whereColumn(
                        'class_year_closures.school_class_id',
                        'student_enrollments.school_class_id'
                    )
                    ->whereNotNull('closed_at')
                    ->where('closed_at', '<=', now());
            });
    }

    public function policy(): ?EjaCompletionPolicy
    {
        return EjaCompletionPolicy::query()
            ->where('inep_stage_code', 70)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Prévia informativa, sem reconhecer automaticamente nenhuma unidade.
     *
     * Cada opção é verificada pelo mesmo resolvedor usado na confirmação.
     * A combinação das opções será validada novamente no POST, inclusive
     * quanto à duplicidade e à capacidade total das fontes.
     */
    public function build(
        School $school,
        StudentEnrollment $entry,
        ?EjaCompletionPolicy $policy,
    ): array {
        abort_unless($entry->school_id === $school->id, 404);

        return DB::connection('tenant')->transaction(function () use (
            $school,
            $entry,
            $policy,
        ): array {
            $pending = [];
            $approved = false;
            $policyValid = false;
            $units = [];

            try {
                $this->evidence->approvedResult($entry, lock: false);
                $approved = true;
            } catch (ValidationException $exception) {
                $pending = $exception->validator->errors()->all();
            }

            if ($policy === null) {
                $pending[] = 'O município ainda não possui política de conclusão da EJA cadastrada.';

                return compact('pending', 'approved', 'policyValid', 'units');
            }

            try {
                $requirements = EjaCompletionUnits::requirements(
                    $policy->curricular_requirements,
                    $policy->required_minutes
                );
            } catch (ValidationException $exception) {
                $pending = [
                    ...$pending,
                    ...$exception->validator->errors()->all(),
                ];

                return compact('pending', 'approved', 'policyValid', 'units');
            }

            $components = CurricularComponent::query()
                ->whereIn('id', array_column($requirements, 'component_id'))
                ->get(['id', 'name'])
                ->keyBy('id');

            foreach ($requirements as $requirement) {
                if (! $components->has($requirement['component_id'])) {
                    $pending[] = 'A política municipal contém componente curricular indisponível.';

                    return compact('pending', 'approved', 'policyValid', 'units');
                }
            }

            $policyValid = true;

            $network = $this->entries($school)
                ->where('student_enrollments.student_id', $entry->student_id)
                ->whereHas('schoolYear', fn ($query) => $query
                    ->where('year', '<=', $entry->schoolYear->year))
                ->with(['schoolClass', 'schoolYear'])
                ->orderBy('student_enrollments.school_year_id')
                ->orderBy('student_enrollments.id')
                ->get();

            $prior = StudentPriorSchoolYear::query()
                ->where('student_id', $entry->student_id)
                ->where('school_year', '<', $entry->schoolYear->year)
                ->whereNotNull('confirmed_at')
                ->whereNotNull('confirmed_by')
                ->orderByDesc('school_year')
                ->get([
                    'id',
                    'school_year',
                    'source_type',
                    'revision_number',
                ]);

            $resolved = [];

            foreach ($requirements as $requirement) {
                $options = [];
                $failures = [];

                foreach ($network as $source) {
                    $label = 'Rede municipal - '.$source->schoolYear->year
                        .' - '.$source->schoolClass->name;

                    $this->addOption(
                        $options,
                        $failures,
                        $resolved,
                        $requirement,
                        'rede',
                        $source->id,
                        $label,
                        fn () => $this->evidence->network(
                            $source,
                            $requirement,
                            lock: false
                        )
                    );
                }

                foreach ($prior as $source) {
                    $types = ['estudos_anteriores'];

                    if ($source->source_type === 'ata') {
                        $types[] = 'aproveitamento_formal';
                    }

                    foreach ($types as $type) {
                        $label = ($type === 'aproveitamento_formal'
                            ? 'Aproveitamento formal'
                            : 'Estudos anteriores')
                            .' - '.$source->school_year
                            .' - revisão '.$source->revision_number;

                        $selection = [
                            'unit_id' => $requirement['unit_id'],
                            'source_type' => $type,
                            'source_id' => $source->id,
                        ];

                        $this->addOption(
                            $options,
                            $failures,
                            $resolved,
                            $requirement,
                            $type,
                            $source->id,
                            $label,
                            fn () => $this->evidence->prior(
                                $entry,
                                $requirement,
                                $selection,
                                lock: false
                            )
                        );
                    }
                }

                $units[] = [
                    'id' => $requirement['unit_id'],
                    'component' => $components->get($requirement['component_id'])->name,
                    'area' => self::AREAS[$requirement['area']],
                    'module' => $requirement['module'],
                    'minutes' => $requirement['minutes'],
                    'options' => $options,
                    'pending' => $options === []
                        ? ($failures !== []
                            ? array_values(array_unique($failures))
                            : ['Nenhuma fonte acadêmica disponível para esta unidade.'])
                        : [],
                ];
            }

            usort($units, fn (array $a, array $b): int => [
                $a['module'],
                $a['area'],
                $a['component'],
                $a['id'],
            ] <=> [
                $b['module'],
                $b['area'],
                $b['component'],
                $b['id'],
            ]);

            if (collect($units)->contains(
                fn (array $unit): bool => $unit['options'] === []
            )) {
                $pending[] = 'Existem unidades curriculares sem fonte suficiente.';
            }

            return [
                'pending' => array_values(array_unique($pending)),
                'approved' => $approved,
                'policyValid' => $policyValid,
                'units' => $units,
            ];
        });
    }

    public static function formatMinutes(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        return number_format($hours, 0, ',', '.').' h'
            .($remaining === 0 ? '' : ' '.$remaining.' min');
    }

    private function addOption(
        array &$options,
        array &$failures,
        array &$resolved,
        array $requirement,
        string $type,
        string $sourceId,
        string $label,
        callable $resolver,
    ): void {
        $key = $type.':'.$sourceId.':'.$requirement['component_id'];

        if (! array_key_exists($key, $resolved)) {
            try {
                $resolved[$key] = [
                    'capacity' => $resolver()['capacity_minutes'],
                    'errors' => [],
                ];
            } catch (ValidationException $exception) {
                $resolved[$key] = [
                    'capacity' => 0,
                    'errors' => $exception->validator->errors()->all(),
                ];
            }
        }

        $result = $resolved[$key];

        if ($result['errors'] !== []) {
            $failures = [...$failures, ...$result['errors']];

            return;
        }

        if ($result['capacity'] < $requirement['minutes']) {
            $failures[] = 'A carga da fonte é inferior à exigida para esta unidade.';

            return;
        }

        $options[] = [
            'value' => $type.':'.$sourceId,
            'label' => $label,
            'capacity_minutes' => $result['capacity'],
        ];
    }
}
