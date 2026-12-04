<?php

namespace App\Http\Controllers;

use App\Academics\SchoolYearLifecycle;
use App\Audit\AuditTrail;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Security\TwoFactorSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SchoolYearLifecycleController extends Controller
{
    public function index(Request $request, string $municipio, SchoolYearLifecycle $lifecycle): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $this->authorizeManager($request, $municipality->id);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $selected = $request->validate(['ano' => ['nullable', 'uuid']])['ano'] ?? null;
        $year = $selected === null ? null : $years->firstWhere('id', $selected);
        abort_if($selected !== null && $year === null, 404);
        $preview = $year === null ? null : $lifecycle->preview($year);

        return response()->view('academics.school-years', compact('municipality', 'years', 'year', 'preview'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $this->authorizeManager($request, $municipality->id);
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:1900,2200'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d'],
            'operation_id' => ['required', 'uuid'],
        ]);
        $this->assertDates($data['start_date'], $data['end_date']);

        $year = DB::connection('tenant')->transaction(function () use ($data): SchoolYear {
            if ($receipt = $this->receipt('school_year.planned_created', $data['operation_id'])) {
                $saved = json_decode($receipt->after, true) ?: [];
                if ((int) ($saved['year'] ?? 0) !== (int) $data['year'] || ($saved['start_date'] ?? null) !== $data['start_date']
                    || ($saved['end_date'] ?? null) !== $data['end_date']) {
                    throw ValidationException::withMessages(['operation_id' => 'Esta confirmação já foi usada com outros dados.']);
                }

                return SchoolYear::query()->findOrFail($receipt->auditable_id);
            }
            if (SchoolYear::query()->where('year', $data['year'])->exists()) {
                throw ValidationException::withMessages(['year' => 'Já existe um ano letivo com esse número.']);
            }
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => $data['year'], 'start_date' => $data['start_date'],
                'end_date' => $data['end_date'], 'status' => 'planned',
            ]);
            app(AuditTrail::class)->record('tenant', 'school_year.planned_created', SchoolYear::class, $year->id, null,
                ['year' => $year->year, 'start_date' => $year->start_date->toDateString(), 'end_date' => $year->end_date->toDateString(),
                    'status' => $year->status, 'operation_id' => $data['operation_id']], role: 'municipal_manager');

            return $year;
        });

        return redirect()->route('academic.school-years.index', ['municipio' => $municipality->slug, 'ano' => $year->id])
            ->with('status', 'Ano planejado criado. O planejamento não ativa o ano.');
    }

    public function open(Request $request, string $municipio, string $ano): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $this->authorizeManager($request, $municipality->id);
        $data = $request->validate(['operation_id' => ['required', 'uuid']]);
        $year = $this->change($ano, 'school_year.opened', $data['operation_id'], function (SchoolYear $year): array {
            if ($year->status !== 'planned') {
                throw ValidationException::withMessages(['ano' => 'Somente um ano planejado pode ser aberto.']);
            }
            $this->assertNoActiveOverlap($year);

            return ['status' => 'active'];
        });

        return redirect()->route('academic.school-years.index', ['municipio' => $municipality->slug, 'ano' => $year->id])
            ->with('status', 'Ano letivo aberto.');
    }

    public function complete(Request $request, string $municipio, string $ano, SchoolYearLifecycle $lifecycle): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $this->authorizeManager($request, $municipality->id);
        $this->requireRecentRealTwoFactor($request);
        $data = $request->validate([
            'operation_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'warnings_acknowledged' => ['sometimes', 'accepted'],
            'warning_reason' => ['nullable', 'string', 'min:10', 'max:500'],
            'dispensations' => ['nullable', 'array'],
            'dispensations.*' => ['nullable', 'string', 'min:10', 'max:500'],
        ]);
        $year = $this->change($ano, 'school_year.completed', $data['operation_id'], function (SchoolYear $year) use ($data, $lifecycle): array {
            if ($year->status !== 'active') {
                throw ValidationException::withMessages(['ano' => 'Somente um ano em andamento pode ser concluído.']);
            }
            $preview = $lifecycle->preview($year);
            if ($preview['blockers'] !== []) {
                throw ValidationException::withMessages(['ano' => 'A conclusão foi bloqueada. Atualize a prévia e resolva os bloqueios.']);
            }
            foreach ($preview['classes'] as $row) {
                if ($row['dispensation'] !== null && blank($data['dispensations'][$row['class']->id] ?? null)) {
                    throw ValidationException::withMessages(['dispensations.'.$row['class']->id => 'Informe o motivo desta dispensa (mínimo de 10 caracteres).']);
                }
            }
            $notAcknowledged = ($data['warnings_acknowledged'] ?? false) === false;

            if ($preview['warnings'] !== [] && ($notAcknowledged || blank($data['warning_reason'] ?? null))) {
                throw ValidationException::withMessages(['warnings_acknowledged' => 'Leia os avisos, confirme a ciência e informe o motivo para prosseguir.']);
            }

            return ['status' => 'completed', 'reason' => trim($data['reason']),
                'warning_reason' => $preview['warnings'] === [] ? null : trim($data['warning_reason']),
                'warnings_acknowledged' => $preview['warnings'] !== [], 'dispensations' => $data['dispensations'] ?? []];
        });

        return redirect()->route('academic.school-years.index', ['municipio' => $municipality->slug, 'ano' => $year->id])
            ->with('status', 'Ano letivo concluído. Matrículas, lista de espera, resultados e documentos foram preservados.');
    }

    public function reopen(Request $request, string $municipio, string $ano): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $this->authorizeManager($request, $municipality->id);
        $this->requireRecentRealTwoFactor($request);
        $data = $request->validate([
            'operation_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $year = $this->change($ano, 'school_year.reopened', $data['operation_id'], function (SchoolYear $year) use ($data): array {
            if ($year->status !== 'completed') {
                throw ValidationException::withMessages(['ano' => 'Somente um ano concluído pode ser reaberto.']);
            }

            $this->assertNoActiveOverlap($year);

            return ['status' => 'active', 'reason' => trim($data['reason'])];
        });

        return redirect()->route('academic.school-years.index', ['municipio' => $municipality->slug, 'ano' => $year->id])
            ->with('status', 'Ano letivo reaberto. Turmas e períodos mantêm seus próprios fechamentos.');
    }

    private function change(string $id, string $action, string $operationId, callable $transition): SchoolYear
    {
        return DB::connection('tenant')->transaction(function () use ($id, $action, $operationId, $transition): SchoolYear {
            $activating = in_array($action, ['school_year.opened', 'school_year.reopened'], true);
            if ($activating) {
                // Serialize abertura e reabertura antes dos locks de linha.
                DB::connection('tenant')->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['school-year-open-overlap']);
            }
            $classIds = SchoolClass::query()->withTrashed()->where('school_year_id', $id)->orderBy('id')
                ->lockForUpdate()->pluck('id');
            if ($activating) {
                // A ordem turma -> anos (por ID) é comum às escritas anuais.
                $years = SchoolYear::query()->where(fn ($query) => $query->whereKey($id)->orWhere('status', 'active'))
                    ->orderBy('id')->lockForUpdate()->get();
                $year = $years->firstWhere('id', $id);
                abort_if($year === null, 404);
            } else {
                $year = SchoolYear::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            }
            if ($receipt = $this->receipt($action, $operationId)) {
                if ($receipt->auditable_id !== $id) {
                    throw ValidationException::withMessages(['operation_id' => 'Esta confirmação pertence a outro ano letivo.']);
                }

                return SchoolYear::query()->findOrFail($receipt->auditable_id);
            }
            $before = ['status' => $year->status];
            $change = $transition($year);
            if (isset($change['status'])) {
                $year->status = $change['status'];
                $year->save();
            }
            $after = ['status' => $year->status, 'reason' => $change['reason'] ?? null,
                'operation_id' => $operationId, 'warnings_acknowledged' => $change['warnings_acknowledged'] ?? false,
                'warning_reason' => $change['warning_reason'] ?? null,
                'dispensation_count' => count(array_filter($change['dispensations'] ?? []))];
            app(AuditTrail::class)->record('tenant', $action, SchoolYear::class, $year->id, $before, $after, role: 'municipal_manager');
            foreach (($change['dispensations'] ?? []) as $classId => $reason) {
                if (filled($reason) && $classIds->contains($classId)) {
                    app(AuditTrail::class)->record('tenant', 'school_year.class_exemption', 'school_year_exemption', $classId,
                        null, ['school_year_id' => $year->id, 'school_class_id' => $classId, 'reason' => trim($reason)], role: 'municipal_manager');
                }
            }

            return $year;
        });
    }

    private function receipt(string $action, string $operationId): ?object
    {
        return DB::connection('tenant')->table('audit_logs')->where('action', $action)
            ->where('auditable_type', SchoolYear::class)
            ->whereRaw("after->>'operation_id' = ?", [$operationId])->first();
    }

    private function assertNoActiveOverlap(SchoolYear $year): void
    {
        $this->assertDates($year->start_date->toDateString(), $year->end_date->toDateString());
        $overlap = SchoolYear::query()->where('id', '<>', $year->id)->where('status', 'active')
            ->whereDate('start_date', '<=', $year->end_date)->whereDate('end_date', '>=', $year->start_date)->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['ano' => 'As datas se sobrepõem às de outro ano em andamento.']);
        }
    }

    private function assertDates(string $start, string $end): void
    {
        if ($start > $end) {
            throw ValidationException::withMessages(['end_date' => 'A data final deve ser igual ou posterior à data inicial.']);
        }
    }

    private function authorizeManager(Request $request, string $municipalityId): void
    {
        abort_unless($request->user()?->status === 'active' && DB::connection('platform')->table('memberships')
            ->where('user_id', $request->user()->id)->where('municipality_id', $municipalityId)
            ->where('role', 'municipal_manager')->where('status', 'active')->exists(), 403);
    }

    private function requireRecentRealTwoFactor(Request $request): void
    {
        $user = $request->user()?->fresh();
        abort_unless($user !== null && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user), 403,
            'Esta ação exige uma confirmação recente do segundo fator.');
    }
}
