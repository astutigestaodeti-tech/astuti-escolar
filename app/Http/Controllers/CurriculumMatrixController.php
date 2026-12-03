<?php

namespace App\Http\Controllers;

use App\Academics\CurriculumMatrices;
use App\Academics\GradeAccess;
use App\Academics\SchoolYearWriteGuard;
use App\Audit\AuditTrail;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\SchoolYear;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CurriculumMatrixController extends Controller
{
    public function index(Request $request, string $municipio, string $ano, CurriculumMatrices $matrices, GradeAccess $access): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->isMunicipalManager($request->user(), $municipality), 403);
        $year = SchoolYear::query()->findOrFail($ano);
        $input = $request->validate(['etapa' => ['nullable', 'integer', Rule::in(array_keys(CurriculumMatrices::STAGES))]]);
        $code = (int) ($input['etapa'] ?? 14);
        $current = $matrices->current($year->id, $code);
        $components = CurricularComponent::query()->where(fn ($query) => $query->where('active', true)
            ->orWhereIn('id', array_column($current?->components ?? [], 'component_id')))
            ->orderBy('display_order')->orderBy('name')->get();

        return response()->view('academics.curriculum-matrix', [
            'municipality' => $municipality, 'year' => $year, 'code' => $code,
            'stages' => CurriculumMatrices::STAGES, 'current' => $current, 'components' => $components,
            'versions' => CurriculumMatrix::query()->where('school_year_id', $year->id)->where('inep_stage_code', $code)
                ->orderByDesc('version')->get(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $ano, CurriculumMatrices $matrices, GradeAccess $access): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        abort_unless($access->isMunicipalManager($request->user(), $municipality), 403);
        $input = $request->validate([
            'code' => ['required', 'integer', Rule::in(array_keys(CurriculumMatrices::STAGES))],
            'expected_version' => ['required', 'integer', 'min:0'],
            'hours' => ['required', 'array', 'max:200'],
            'hours.*' => ['nullable', 'string', 'regex:/\A[0-9]{1,4}(?:[,.][0-9]{1,2})?\z/D'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        DB::connection('tenant')->transaction(function () use ($request, $ano, $input, $matrices): void {
            $year = app(SchoolYearWriteGuard::class)->lock($ano, allowPlanned: true);
            $code = (int) $input['code'];
            $current = $matrices->current($year->id, $code);
            $version = $current?->version ?? 0;
            if ($version !== (int) $input['expected_version']) {
                throw ValidationException::withMessages(['expected_version' => 'A matriz mudou. Reabra a configuração antes de salvar.']);
            }
            $reason = trim((string) ($input['reason'] ?? ''));
            if ($version > 0 && mb_strlen($reason) < 10) {
                throw ValidationException::withMessages(['reason' => 'Justifique a nova versão com pelo menos 10 caracteres.']);
            }
            $items = [];
            $allowed = CurricularComponent::query()->where(fn ($query) => $query->where('active', true)
                ->orWhereIn('id', array_column($current?->components ?? [], 'component_id')))->get()->keyBy('id');
            foreach ($input['hours'] as $id => $raw) {
                if ($raw === null || $raw === '') {
                    continue;
                }
                $component = $allowed->get($id);
                $hours = (float) str_replace(',', '.', (string) $raw);
                if ($component === null || $hours <= 0 || $hours > 9999) {
                    throw ValidationException::withMessages(['hours' => 'Informe componente válido e carga positiva.']);
                }
                $items[] = ['component_id' => $component->id, 'name' => $component->name, 'hours' => $hours];
            }
            if ($items === []) {
                throw ValidationException::withMessages(['hours' => 'Informe a carga de pelo menos um componente.']);
            }
            $matrix = CurriculumMatrix::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'inep_stage_code' => $code,
                'version' => $version + 1, 'components' => $items, 'created_by' => $request->user()->id,
                'created_at' => now(), 'reason' => $reason === '' ? null : $reason,
            ]);
            app(AuditTrail::class)->record('tenant', 'academic.curriculum_matrix.created', CurriculumMatrix::class, $matrix->id,
                $current?->only(['school_year_id', 'inep_stage_code', 'version']),
                $matrix->only(['school_year_id', 'inep_stage_code', 'version']));
        });

        return redirect()->route('academic.curriculum-matrix.index', ['municipio' => $municipality->slug, 'ano' => $ano, 'etapa' => $input['code']])
            ->with('status', 'Versão da matriz curricular registrada.');
    }
}
