<?php

namespace App\Http\Controllers;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Academics\GradeAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\ExternalAssessmentEquivalence;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AssessmentPolicyController extends Controller
{
    public function index(Request $request, string $municipio, string $ano, GradeAccess $access, AssessmentCalculation $calculation): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->isMunicipalManager($request->user(), $municipality), 403);
        $year = SchoolYear::query()->findOrFail($ano);
        $data = $request->validate(['grupo' => ['nullable', Rule::in(array_keys(AssessmentStage::GROUPS))]]);
        $group = $data['grupo'] ?? 'early';
        $periods = AcademicPeriod::query()->where('school_year_id', $ano)->orderBy('number')->get();
        $policy = $calculation->forGroup($calculation->policies($ano), $group);
        $history = AssessmentPolicy::query()->where('school_year_id', $ano)->where('stage_group', $group)->orderByDesc('version')->get();
        $frozen = $periods->contains(fn (AcademicPeriod $period): bool => $period->closed_at !== null);
        $groups = AssessmentStage::GROUPS;

        return response()->view('academics.assessment-policy', compact('municipality', 'year', 'group', 'groups', 'policy', 'history', 'periods', 'frozen'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $ano, GradeAccess $access, AssessmentCalculation $calculation): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->isMunicipalManager($request->user(), $municipality), 403);
        $data = $request->validate([
            'stage_group' => ['required', Rule::in(array_keys(AssessmentStage::GROUPS))],
            'version' => ['required', 'integer', 'min:0'],
            'form' => ['required', Rule::in(['numeric', 'concept', 'opinion', 'numeric_opinion'])],
            'maximum' => ['required', 'integer', Rule::in([10, 100])],
            'decimals' => ['required', 'integer', 'between:0,2'],
            'minimum' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'lte:maximum'],
            'attendance_minimum' => ['required', 'numeric', 'decimal:0,2', 'between:0,100'],
            'formula' => ['required', Rule::in(['arithmetic', 'weighted'])],
            'weights' => ['nullable', 'array', 'max:4'],
            'weights.*' => ['required_if:formula,weighted', 'nullable', 'numeric', 'decimal:0,2', 'between:0.01,1000'],
            'rounding' => ['required', Rule::in(['none', 'tenth', 'half'])],
            'concepts_text' => ['nullable', 'string', 'max:1000'],
            'instruments' => ['required', 'boolean'],
            'parallel_recovery' => ['sometimes', 'required', 'boolean'],
            'final_recovery' => ['sometimes', 'required', 'boolean'],
            'partial_recovery' => ['sometimes', 'required', 'boolean'],
            'justified_absences' => ['sometimes', 'required', Rule::in(array_keys(AssessmentCalculation::JUSTIFIED_ABSENCES))],
            'recovery_rule' => ['sometimes', 'required', Rule::in(['highest', 'average'])],
            'recalculate' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $concepts = preg_split('/\R/u', (string) ($data['concepts_text'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $concepts = array_values(array_filter(array_map('trim', $concepts), fn (string $label): bool => $label !== ''));
        if (count($concepts) > 20 || count(array_unique(array_map(fn (string $label): string => mb_strtolower($label), $concepts))) !== count($concepts)
            || collect($concepts)->contains(fn (string $label): bool => mb_strlen($label) > 40)
            || ($data['form'] === 'concept' && count($concepts) < 2)) {
            throw ValidationException::withMessages(['concepts_text' => 'Informe uma lista ordenada de conceitos distintos (2 a 20 para avaliação por conceito, até 40 caracteres por item).']);
        }
        $values = [
            'compatible' => false,
            'form' => $data['form'], 'maximum' => (int) $data['maximum'], 'decimals' => (int) $data['decimals'],
            'minimum' => (float) $data['minimum'], 'attendance_minimum' => (float) $data['attendance_minimum'],
            'formula' => $data['formula'],
            'weights' => $data['formula'] === 'weighted' ? array_map('floatval', array_values($data['weights'] ?? [])) : [],
            'rounding' => $data['rounding'], 'concepts' => $data['form'] === 'concept' ? $concepts : [],
            'instruments' => (bool) $data['instruments'],
            'parallel_recovery' => (bool) ($data['parallel_recovery'] ?? false),
            'final_recovery' => (bool) ($data['final_recovery'] ?? false),
            'partial_recovery' => (bool) ($data['partial_recovery'] ?? false),
            'justified_absences' => $data['justified_absences'] ?? 'absence',
            'recovery_rule' => $data['recovery_rule'] ?? 'highest',
        ];
        if (! AssessmentCalculation::numeric($values)
            && ($values['instruments'] || $values['parallel_recovery'] || $values['final_recovery'] || $values['partial_recovery'])) {
            throw ValidationException::withMessages(['form' => 'Instrumentos e recuperação numéricos exigem avaliação numérica ou numérica com parecer.']);
        }
        if ($values['partial_recovery'] && ! $values['instruments']) {
            throw ValidationException::withMessages(['partial_recovery' => 'A recuperação de cada avaliação parcial exige instrumentos com pesos.']);
        }
        $group = $data['stage_group'];

        DB::connection('tenant')->transaction(function () use ($ano, $request, $access, $municipality, $calculation, $data, $group, $values): void {
            $year = app(SchoolYearWriteGuard::class)->lock($ano, allowPlanned: true);
            abort_unless($access->isMunicipalManager($request->user(), $municipality)
                && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()), 403);
            $periods = AcademicPeriod::query()->where('school_year_id', $ano)->orderBy('number')->lockForUpdate()->get();
            $current = $calculation->forGroup($calculation->policies($ano), $group);
            if ((int) $data['version'] !== $current['version']) {
                throw ValidationException::withMessages(['version' => 'A política mudou. Abra a página novamente.']);
            }
            if ($values['formula'] === 'weighted' && (count($values['weights']) !== $periods->count()
                || $periods->isEmpty() || min($values['weights']) <= 0
                || array_keys($data['weights']) !== range(0, $periods->count() - 1))) {
                throw ValidationException::withMessages(['weights' => 'Informe um peso positivo para cada período, na ordem do calendário vigente.']);
            }
            if (array_intersect_key($current, $values) == $values) {
                return;
            }
            $frozen = $periods->contains(fn (AcademicPeriod $period): bool => $period->closed_at !== null);
            $reason = trim((string) ($data['reason'] ?? ''));
            if ($frozen && (! ($data['recalculate'] ?? false) || mb_strlen($reason) < 10)) {
                throw ValidationException::withMessages(['reason' => 'Política congelada. Confirme explicitamente o recálculo e informe motivo de pelo menos 10 caracteres.']);
            }

            // Recalcular significa ativar outra versão para as médias derivadas,
            // sem regravar notas ou decisões humanas. Não converter escalas.
            $classes = SchoolClass::query()->where('school_year_id', $ano)->get()->keyBy('id');
            $codes = SchoolClassCensus::query()->whereIn('school_class_id', $classes->keys())->pluck('inep_stage_code', 'school_class_id');
            $enrollments = StudentEnrollment::query()->where('school_year_id', $ano)->whereIn('school_class_id', $classes->keys())->get()
                ->filter(fn (StudentEnrollment $item): bool => AssessmentStage::forEnrollment($codes->get($item->school_class_id), $item) === $group);
            if (ClassYearClosure::query()->whereIn('school_class_id', $enrollments->pluck('school_class_id')->unique())->whereNotNull('closed_at')->exists()) {
                throw ValidationException::withMessages(['reason' => 'Há turmas encerradas neste grupo. Reabra-as antes de recalcular a política.']);
            }
            $grades = GradeEntry::query()->whereIn('student_enrollment_id', $enrollments->pluck('id'))->whereNotNull('grade')->get();
            if ($grades->isNotEmpty() && ($current['maximum'] !== $values['maximum'] || ! AssessmentCalculation::numeric($values)
                || $grades->contains(fn (GradeEntry $grade): bool => (float) $grade->grade > $values['maximum']
                    || (float) $grade->grade !== round((float) $grade->grade, $values['decimals'])))) {
                throw ValidationException::withMessages(['maximum' => 'As notas existentes não podem ser convertidas de escala, precisão ou forma automaticamente. Preserve os registros originais.']);
            }
            $attempts = AssessmentAttempt::query()->whereIn('student_enrollment_id', $enrollments->pluck('id'))
                ->where('stage_group', $group)->whereNotNull('grade')->get();
            if ($attempts->isNotEmpty() && ($current['maximum'] !== $values['maximum'] || ! AssessmentCalculation::numeric($values)
                || $attempts->contains(fn (AssessmentAttempt $attempt): bool => (float) $attempt->grade > $values['maximum']
                    || (float) $attempt->grade !== round((float) $attempt->grade, $values['decimals'])))) {
                throw ValidationException::withMessages(['maximum' => 'Preserve a escala e precisão das tentativas existentes.']);
            }
            $equivalences = ExternalAssessmentEquivalence::query()->join('external_assessments as ext', 'ext.id', '=', 'external_assessment_equivalences.external_assessment_id')
                ->whereIn('ext.student_enrollment_id', $enrollments->pluck('id'))->whereNotNull('external_assessment_equivalences.equivalent_grade')
                ->pluck('external_assessment_equivalences.equivalent_grade');
            if ($equivalences->isNotEmpty() && ($current['maximum'] !== $values['maximum'] || $current['form'] !== $values['form']
                || $equivalences->contains(fn (string $grade): bool => $values['form'] === 'concept'
                    ? ! in_array($grade, $values['concepts'], true) : ! $calculation->validGrade($grade, $values)))) {
                throw ValidationException::withMessages(['maximum' => 'Preserve a escala e a forma das equivalências já decididas.']);
            }
            // Gabarito recalculado no servidor antes de ativar a nova versão.
            // Médias não são persistidas; boletim e resultado leem esta política.
            $recalculated = 0;
            foreach ($enrollments->groupBy('school_class_id') as $classId => $classEnrollments) {
                $supplemental = $calculation->supplemental($classId, $classEnrollments->pluck('id'), $periods);
                foreach ($classEnrollments as $enrollment) {
                    $entries = $grades->where('student_enrollment_id', $enrollment->id);
                    $studentAttempts = $supplemental['attempts']->get($enrollment->id, collect());
                    $componentIds = $entries->pluck('curricular_component_id')->merge($studentAttempts->pluck('curricular_component_id'))->unique();
                    foreach ($componentIds as $componentId) {
                        $calculation->componentResult($entries->where('curricular_component_id', $componentId), $periods,
                            [...$values, 'stage_group' => $group], $supplemental['instruments']->where('curricular_component_id', $componentId),
                            $studentAttempts->where('curricular_component_id', $componentId), $periods->every(fn (AcademicPeriod $period): bool => $period->closed_at !== null));
                        $recalculated++;
                    }
                }
            }
            $policy = AssessmentPolicy::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'stage_group' => $group,
                'version' => $current['version'] + 1, ...$values,
                'recalculated' => $frozen, 'reason' => $reason === '' ? null : $reason,
                'created_by' => $request->user()->id, 'created_at' => now(),
            ]);
            app(AuditTrail::class)->record('tenant', 'academic.assessment_policy.versioned', AssessmentPolicy::class, $policy->id,
                $current, [...$policy->toArray(), 'recalculated_components' => $recalculated, 'reason_changed' => $reason !== ''], role: 'municipal_manager');
        });

        return redirect()->route('academic.assessment-policy.index', ['municipio' => $municipality->slug, 'ano' => $ano, 'grupo' => $group])
            ->with('status', 'Política de avaliação registrada. As notas originais e decisões confirmadas permanecem preservadas.');
    }
}
