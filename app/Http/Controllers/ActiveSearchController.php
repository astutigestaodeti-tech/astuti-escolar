<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\SchoolYearReference;
use App\Attendance\ActiveSearchAlerts;
use App\Attendance\AttendanceAlertPolicy;
use App\Attendance\AttendanceCommunication;
use App\Attendance\AttendanceConferenceAccess;
use App\Audit\AuditTrail;
use App\Documents\VerificationCode;
use App\Models\Platform\Municipality;
use App\Models\Tenant\ActiveSearchCase;
use App\Models\Tenant\ActiveSearchContact;
use App\Models\Tenant\ActiveSearchParameter;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentGuardian;
use App\Multiprofessional\TeamAccess;
use App\Security\TwoFactorSession;
use App\Students\PickupRestriction;
use App\Support\Qr\VerificationQrCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ActiveSearchController extends Controller
{
    public function __construct(private readonly ActiveSearchAlerts $alerts) {}

    public function network(Request $request, string $municipio): Response
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $reference = $this->selectedYear($request, $years);
        $year = $reference->year;
        $settings = $year ? $this->alerts->parameters($year) : null;
        $cases = $year ? ActiveSearchCase::query()->where('school_year_id', $year->id)->get() : collect();
        $schools = School::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        $versions = $year ? app(AttendanceAlertPolicy::class)->versions($year, $settings) : collect();
        $deliveries = $year ? IssuedDocument::query()->where('snapshot_school_year', $year->year)
            ->where('legal_trigger_key', AttendanceCommunication::LEGAL_TRIGGER)->get(['school_id', 'sent_on', 'received_on', 'revoked_at'])->groupBy('school_id') : collect();
        $rows = $schools->map(function (School $school) use ($cases, $year, $deliveries): array {
            $alerts = $year ? collect($this->alerts->summaries($school, $year, $this->alerts->enrollments($school, $year, summaryOnly: true), today())) : collect();
            $items = $cases->where('school_id', $school->id);
            $returned = $items->filter(fn (ActiveSearchCase $item): bool => $item->returned_at !== null);
            $monthReturns = $returned->filter(fn (ActiveSearchCase $item): bool => $item->returned_at->isSameMonth(today()));
            $average = $returned->avg(fn (ActiveSearchCase $item): float => $item->opened_at->diffInDays($item->returned_at));

            return [
                'school' => $school,
                'pedagogical' => $alerts->where('pedagogical_alert', true)->count(),
                'annual_risk' => $alerts->where('annual_risk', true)->count(),
                'legal' => $alerts->where('legal_trigger', true)->count(),
                'sent' => $deliveries->get($school->id, collect())->whereNotNull('sent_on')->count(),
                'received' => $deliveries->get($school->id, collect())->whereNotNull('received_on')->count(),
                'open' => $items->whereIn('status', ['open', 'referred'])->count(),
                'returns' => $monthReturns->count(),
                'average' => $average === null ? null : round($average, 1),
            ];
        });

        $returned = $cases->filter(fn (ActiveSearchCase $item): bool => $item->returned_at !== null);
        $networkAverage = $returned->avg(fn (ActiveSearchCase $item): float => $item->opened_at->diffInDays($item->returned_at));

        return response()->view('active-search.network', compact('municipality', 'years', 'year', 'reference', 'settings', 'versions', 'rows', 'networkAverage'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function saveParameters(Request $request, string $municipio): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $input = $request->validate([
            'ano_id' => ['required', 'uuid'],
            'dias' => ['required', 'integer', 'between:1,30'],
            'frequencia' => ['required', 'integer', 'between:1,100'],
            'modalidade' => ['nullable', Rule::in(array_keys(AttendanceAlertPolicy::MODALITIES))],
            'percentual_legal' => ['required_with:modalidade', 'integer', 'between:1,30'],
            'minimo_eja' => ['required_if:modalidade,eja', 'nullable', 'integer', 'between:1,100'],
        ]);
        $year = SchoolYear::query()->findOrFail($input['ano_id']);
        if (isset($input['modalidade'])) {
            app(AttendanceAlertPolicy::class)->append($year, $input['modalidade'], $input, (string) $request->user()->id);

            return redirect()->route('active-search.network', ['municipio' => $municipality->slug, 'ano' => $year->year])
                ->with('status', 'Nova versão dos parâmetros registrada.');
        }

        DB::connection('tenant')->transaction(function () use ($year, $input, $request): void {
            SchoolYear::query()->whereKey($year->id)->lockForUpdate()->firstOrFail();
            $record = ActiveSearchParameter::query()->where('school_year_id', $year->id)->first();
            $before = $record?->only(['school_year_id', 'consecutive_days', 'monthly_percentage', 'updated_by']);
            $record ??= new ActiveSearchParameter(['id' => (string) Str::uuid(), 'school_year_id' => $year->id]);
            $record->fill(['consecutive_days' => $input['dias'], 'monthly_percentage' => $input['frequencia'], 'updated_by' => $request->user()->id])->save();
            app(AuditTrail::class)->record('tenant', 'active_search.parameters.saved', ActiveSearchParameter::class,
                $record->id, $before, $record->only(['school_year_id', 'consecutive_days', 'monthly_percentage', 'updated_by']));
            // Clientes anteriores continuam atualizando a triagem geral, mas cada
            // modalidade recebe uma nova versão sem alterar o gatilho legal vigente.
            $policy = app(AttendanceAlertPolicy::class);
            foreach ($policy->versions($year, ['days' => $input['dias'], 'percentage' => $input['frequencia']]) as $modality => $version) {
                $policy->append($year, $modality, [...$input, 'percentual_legal' => $version['legal_percentage'],
                    'minimo_eja' => $version['eja_minimum']], (string) $request->user()->id);
            }
        });

        return redirect()->route('active-search.network', ['municipio' => $municipality->slug, 'ano' => $year->year])
            ->with('status', 'Parâmetros atualizados.');
    }

    public function school(Request $request, string $municipio, string $escola): Response|RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        $canManageCases = app(AttendanceCommunication::class)->roles($request->user(), $municipality, $school) !== [];
        if (! $canManageCases && app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality)) {
            // Auditoria de 02/01/2027 (AU-007): a lista com nomes fica com a escola;
            // a gestão municipal vê os números dela, sem nomes, e é avisada disso.
            return redirect()->route('active-search.network', ['municipio' => $municipio, 'ano' => $request->query('ano'), 'escola' => $school->id])
                ->with('aviso_busca_ativa', $school->name);
        }
        abort_unless($canManageCases || app(AttendanceConferenceAccess::class)->school($request->user(), $municipality, $school), 403);
        $years = SchoolYear::query()->orderByDesc('year')->get();
        $reference = $this->selectedYear($request, $years);
        $year = $reference->year;
        $settings = $year ? $this->alerts->parameters($year) : null;
        $enrollments = $year ? $this->alerts->enrollments($school, $year) : collect();
        $summaries = $year ? $this->alerts->summaries($school, $year, $enrollments, today()) : [];
        $cases = $year && $canManageCases ? ActiveSearchCase::query()->where('school_id', $school->id)
            ->where('school_year_id', $year->id)->get()->keyBy('enrollment_id') : collect();
        $alerted = $enrollments->filter(fn ($entry): bool => $summaries[$entry->id]['requires_review'] ?? false);
        $withoutContact = $canManageCases && $request->boolean('sem_contato');
        if ($withoutContact && $canManageCases) {
            $contacted = ActiveSearchContact::query()->whereIn('active_search_case_id', $cases->pluck('id'))->pluck('active_search_case_id')->flip();
            $alerted = $alerted->filter(fn ($entry): bool => ($summaries[$entry->id]['legal_trigger'] ?? false) || ($summaries[$entry->id]['legal_review'] ?? false) || ! $contacted->has($cases->get($entry->id)?->id ?? ''));
        }
        $caseEnrollments = StudentEnrollment::query()->where('school_id', $school->id)
            ->whereIn('id', $cases->keys())->with(['student', 'schoolClass'])->get()->keyBy('id');

        $episodePage = null;
        $episodeActor = $request->user()->fresh();
        if ($year !== null && $canManageCases && $episodeActor !== null
            && Gate::forUser($episodeActor)->allows('manageStudents', [$school, $municipality])
            && app(AttendanceCommunication::class)->roles($episodeActor, $municipality, $school) !== []
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $episodeActor)) {
            $episodePage = app(BuscaAtivaEpisodiosController::class)->schoolPage($request, $school->id, $year->id, 1);
        }

        return response()->view('active-search.school', compact('episodePage', 'municipality', 'school', 'years', 'year', 'reference', 'settings', 'summaries', 'alerted', 'cases', 'caseEnrollments', 'withoutContact', 'canManageCases'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function classAlerts(Request $request, string $municipio, string $escola, string $turma): Response|RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        $class = SchoolClass::query()->where('school_id', $school->id)->where('status', 'active')->with('schoolYear')->findOrFail($turma);
        $access = app(GradeAccess::class);
        if ($access->isMunicipalManager($request->user(), $municipality)
            && ! app(AttendanceConferenceAccess::class)->nominal($request->user(), $municipality, $school, $class)) {
            return redirect()->route('active-search.network', ['municipio' => $municipio, 'ano' => $class->schoolYear->year, 'escola' => $school->id])
                ->with('aviso_busca_ativa', $school->name.' - '.$class->name);
        }
        abort_unless($access->isManagement($request->user(), $municipality, $school)
            || app(AttendanceConferenceAccess::class)->nominal($request->user(), $municipality, $school, $class), 403);
        $year = $class->schoolYear;
        $settings = $this->alerts->parameters($year);
        $enrollments = $this->alerts->enrollments($school, $year, $class->id);
        $summaries = $this->alerts->summaries($school, $year, $enrollments, today());
        $alerted = $enrollments->filter(fn ($entry): bool => $summaries[$entry->id]['requires_review'] ?? false);

        return response()->view('active-search.class', compact('municipality', 'school', 'class', 'settings', 'summaries', 'alerted'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function detail(Request $request, string $municipio, string $escola, string $matricula): Response
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $entry = $this->enrollment($school, $matricula);
        $case = ActiveSearchCase::query()->where('enrollment_id', $entry->id)->where('school_id', $school->id)->first();
        abort_unless($case !== null || $entry->status === 'active', 404);
        $contacts = $case ? ActiveSearchContact::query()->where('active_search_case_id', $case->id)->orderBy('contact_date')->orderBy('created_at')->get() : collect();
        $documents = $case ? IssuedDocument::query()->where('kind', 'active_search_referral')->where('active_search_case_id', $case->id)->orderByDesc('issued_at')->get() : collect();
        $summary = $this->alerts->summaries($school, $entry->schoolYear, collect([$entry]), today())[$entry->id] ?? null;
        $canReferTeam = $entry->status === 'active' && $case !== null && in_array($case->status, ['open', 'referred'], true)
            && app(TeamAccess::class)->isDirector($request->user(), $municipality, $school);
        $recipients = $entry->status === 'active' ? app(AttendanceCommunication::class)->recipients($entry->student_id) : collect();
        $canIssueLegal = in_array('school_director', app(AttendanceCommunication::class)->roles($request->user(), $municipality, $school), true);
        app(AuditTrail::class)->record('tenant', 'active_search.case.viewed', ActiveSearchCase::class, $case?->id);

        return response()->view('active-search.detail', compact('municipality', 'school', 'entry', 'case', 'contacts', 'documents', 'summary', 'canReferTeam', 'recipients', 'canIssueLegal'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function saveCase(Request $request, string $municipio, string $escola, string $matricula): RedirectResponse
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $input = $request->validate([
            'situacao' => ['required', Rule::in(['open', 'returned', 'referred', 'closed'])],
            'motivo' => ['nullable', Rule::in(array_keys(ActiveSearchCase::REASONS))],
            'encerramento' => ['nullable', Rule::in(array_keys(AttendanceCommunication::CLOSURE_REASONS))],
        ]);
        DB::connection('tenant')->transaction(function () use ($school, $matricula, $input, $request): void {
            $entry = $this->enrollment($school, $matricula, true);
            $case = ActiveSearchCase::query()->where('enrollment_id', $entry->id)->where('school_id', $school->id)->lockForUpdate()->first();
            abort_unless($case !== null || $entry->status === 'active', 404);
            if ($input['situacao'] === 'referred' && $case?->status !== 'referred') {
                throw ValidationException::withMessages(['situacao' => 'Emita o documento para registrar o encaminhamento.']);
            }
            if ($case === null && $input['situacao'] !== 'open') {
                throw ValidationException::withMessages(['situacao' => 'Abra o caso antes de mudar sua situação.']);
            }
            $before = $case?->only(['id', 'status', 'opened_at', 'returned_at']);
            $previousReason = $case?->reason_category;
            $case ??= new ActiveSearchCase([
                'id' => (string) Str::uuid(), 'enrollment_id' => $entry->id, 'school_id' => $school->id,
                'school_year_id' => $entry->school_year_id, 'student_id' => $entry->student_id, 'opened_at' => now(),
            ]);
            if (in_array($input['situacao'], ['returned', 'closed'], true)) {
                $summary = $this->alerts->summaries($school, $entry->schoolYear, collect([$entry]), today())[$entry->id] ?? [];
                if (($input['encerramento'] ?? null) !== 'regular_return' || ! ($summary['regular_return'] ?? false)) {
                    throw ValidationException::withMessages(['encerramento' => 'Confirme o retorno regular em três dias letivos consecutivos com presença registrada.']);
                }
                $case->closure_reason = 'regular_return';
            } else {
                $case->closure_reason = null;
            }
            if (in_array($input['situacao'], ['returned', 'closed'], true) && $case->returned_at === null) {
                $case->returned_at = now();
            }
            $case->fill(['status' => $input['situacao'], 'reason_category' => $input['motivo'] ?? null, 'updated_by' => $request->user()->id])->save();
            // O motivo, mesmo em categoria fechada, não é copiado para a auditoria.
            app(AuditTrail::class)->record('tenant', 'active_search.case.saved', ActiveSearchCase::class,
                $case->id, $before, [
                    ...$case->only(['id', 'status', 'opened_at', 'returned_at', 'updated_by', 'closure_reason']),
                    'reason_changed' => $previousReason !== $case->reason_category,
                ]);
        });

        return $this->backToCase($municipality->slug, $school->id, $matricula)->with('status', 'Ficha atualizada.');
    }

    public function contact(Request $request, string $municipio, string $escola, string $matricula): RedirectResponse
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $input = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'responsavel' => ['required', 'uuid'],
            'operacao' => ['required', 'uuid'],
            'meio' => ['required', Rule::in(array_keys(AttendanceCommunication::CHANNELS))],
            'resultado' => ['required', Rule::in(array_keys(AttendanceCommunication::OUTCOMES))],
        ]);
        DB::connection('tenant')->transaction(function () use ($school, $matricula, $input, $request): void {
            $entry = $this->enrollment($school, $matricula, true);
            Student::query()->whereKey($entry->student_id)->lockForUpdate()->firstOrFail();
            $case = ActiveSearchCase::query()->where('school_id', $school->id)->where('enrollment_id', $entry->id)->lockForUpdate()->first();
            $existing = ActiveSearchContact::query()->where('operation_id', $input['operacao'])->first();
            if ($existing !== null) {
                abort_unless($case !== null && $existing->active_search_case_id === $case->id, 403);
                if ($existing->recipient_guardian_id !== $input['responsavel'] || $existing->contact_date->toDateString() !== $input['data']
                    || $existing->channel !== $input['meio'] || $existing->outcome !== $input['resultado']) {
                    throw ValidationException::withMessages(['operacao' => 'Esta operação já foi registrada com outros dados.']);
                }

                return;
            }
            abort_unless($entry->status === 'active' && $entry->ended_at === null, 403);
            $link = StudentGuardian::query()->where('student_id', $entry->student_id)->where('guardian_id', $input['responsavel'])->lockForUpdate()->first();
            if ($link !== null) {
                $link->setRelation('guardian', Guardian::query()->whereKey($link->guardian_id)->lockForUpdate()->first());
            }
            if ($link === null || ! ($link->is_legal_guardian || $link->is_primary_contact)
                || ! app(PickupRestriction::class)->allows($entry->student_id, $link)) {
                throw ValidationException::withMessages(['responsavel' => 'Responsável não autorizado para esta comunicação.']);
            }
            if ($input['data'] < max($entry->schoolYear->start_date->toDateString(), $entry->started_at?->toDateString() ?? '')
                || $input['data'] > $entry->schoolYear->end_date->toDateString()) {
                throw ValidationException::withMessages(['data' => 'A data precisa estar dentro do vínculo e do ano letivo.']);
            }
            if ($case?->status === 'closed') {
                throw ValidationException::withMessages(['data' => 'Reabra o caso antes de registrar outro contato.']);
            }
            if ($case === null) {
                $summary = $this->alerts->summaries($school, $entry->schoolYear, collect([$entry]), today())[$entry->id] ?? [];
                if (! ($summary['requires_review'] ?? false)) {
                    throw ValidationException::withMessages(['data' => 'Não há alerta para revisão nesta matrícula.']);
                }
                $case = $this->openCase($entry, (string) $request->user()->id);
            }
            $contact = ActiveSearchContact::query()->create([
                'id' => (string) Str::uuid(), 'active_search_case_id' => $case->id,
                'contact_date' => $input['data'], 'channel' => $input['meio'],
                'outcome' => $input['resultado'], 'recorded_by' => $request->user()->id,
                'recipient_guardian_id' => $link->guardian_id, 'operation_id' => $input['operacao'],
            ]);
            app(AuditTrail::class)->record('tenant', 'active_search.contact.recorded', ActiveSearchContact::class,
                $contact->id, null, $contact->only(['id', 'active_search_case_id', 'contact_date', 'recorded_by']));
        });

        return $this->backToCase($municipality->slug, $school->id, $matricula)->with('status', 'Contato registrado.');
    }

    public function issue(Request $request, string $municipio, string $escola, string $matricula): RedirectResponse
    {
        return $this->issueReferral($request, $escola, $matricula, false);
    }

    public function issueLegal(Request $request, string $municipio, string $escola, string $matricula): RedirectResponse
    {
        return $this->issueReferral($request, $escola, $matricula, true);
    }

    private function issueReferral(Request $request, string $escola, string $matricula, bool $legal): RedirectResponse
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $this->requireDirector($request, $municipality, $school);
        $request->validate(['confirmar' => ['accepted']]);
        $document = DB::connection('tenant')->transaction(function () use ($municipality, $school, $matricula, $request, $legal): IssuedDocument {
            $entry = $this->enrollment($school, $matricula, true);
            Student::query()->whereKey($entry->student_id)->lockForUpdate()->firstOrFail();
            if ($legal) {
                $existing = IssuedDocument::query()->where('student_id', $entry->student_id)
                    ->where('snapshot_school_year', $entry->schoolYear->year)->where('legal_trigger_key', AttendanceCommunication::LEGAL_TRIGGER)->first();
                if ($existing !== null) {
                    if ($existing->school_id !== $school->id || $existing->enrollment_id !== $entry->id || $existing->revoked_at !== null) {
                        throw ValidationException::withMessages(['confirmar' => 'Já existe um ofício para este aluno e gatilho no ano. A direção deve conferir o registro existente.']);
                    }

                    return $existing;
                }
                abort_unless($entry->status === 'active' && $entry->ended_at === null, 403);
            }
            $summary = $this->alerts->summaries($school, $entry->schoolYear, collect([$entry]), today())[$entry->id] ?? [];
            $case = ActiveSearchCase::query()->where('school_id', $school->id)->where('enrollment_id', $entry->id)->lockForUpdate()->first();
            if ($legal) {
                if (! ($summary['legal_trigger'] ?? false)) {
                    throw ValidationException::withMessages(['confirmar' => 'O gatilho legal da LDB precisa estar ativo e conferido.']);
                }
                $annual = $summary['annual'];
                $case ??= $this->openCase($entry, (string) $request->user()->id);
                $summary = [
                    'period_start' => $entry->schoolYear->start_date->toDateString(),
                    'period_end' => min(today()->toDateString(), $entry->schoolYear->end_date->toDateString()),
                    'absences_total' => $annual['absent'] + $annual['justified'],
                    'school_days' => $annual['planned'],
                    'expected_days' => $annual['expected'],
                    'registered_days' => $annual['marks'],
                ];
            } else {
                // ECA, art. 56, II: preserva o fluxo da busca ativa. A direção
                // confirma o esgotamento dos recursos escolares, sem limiar da LDB.
                if ($case === null || ! in_array($case->status, ['open', 'referred'], true)) {
                    throw ValidationException::withMessages(['confirmar' => 'Abra o caso antes de emitir o encaminhamento pela busca ativa.']);
                }
                if (($summary['absences'] ?? 0) + ($summary['justified'] ?? 0) === 0) {
                    throw ValidationException::withMessages(['confirmar' => 'Não existem faltas registradas no período para fundamentar o encaminhamento.']);
                }
                $summary = array_intersect_key($summary, array_flip(['streak', 'absences', 'justified', 'monthly', 'month', 'alert']));
            }
            $contacts = ActiveSearchContact::query()->where('active_search_case_id', $case->id)->orderBy('contact_date')->orderBy('created_at')->get();
            if (! $legal && $contacts->isEmpty()) {
                throw ValidationException::withMessages(['confirmar' => 'Registre as tentativas de contato antes de emitir o encaminhamento pela busca ativa.']);
            }
            $code = null;
            for ($attempt = 0; $attempt < 12; $attempt++) {
                $candidate = VerificationCode::generate();
                if (! IssuedDocument::query()->where('verification_code', $candidate)->exists()) {
                    $code = $candidate;
                    break;
                }
            }
            if ($code === null) {
                throw new RuntimeException('Não foi possível gerar o código de verificação.');
            }
            $document = IssuedDocument::query()->create([
                'id' => (string) Str::uuid(), 'kind' => 'active_search_referral',
                'active_search_case_id' => $case->id, 'student_id' => $entry->student_id,
                'legal_trigger_key' => $legal ? AttendanceCommunication::LEGAL_TRIGGER : null,
                'school_id' => $school->id, 'enrollment_id' => $entry->id, 'verification_code' => $code,
                'issued_by' => $request->user()->id, 'issued_at' => now(),
                'snapshot_student_name' => $entry->student->full_name, 'snapshot_school_name' => $school->name,
                'snapshot_municipality_name' => $municipality->legal_name, 'snapshot_school_year' => $entry->schoolYear->year,
                'snapshot_stage' => $entry->schoolClass?->stage, 'snapshot_class_name' => $entry->schoolClass?->name,
                'snapshot_shift' => $entry->schoolClass?->shift,
                'referral_snapshot' => [
                    'legal_basis' => $legal ? 'ldb_12_viii' : 'eca_56_ii',
                    'summary' => $summary,
                    'contacts' => $contacts->map(fn (ActiveSearchContact $contact): array => [
                        'date' => $contact->contact_date->toDateString(), 'channel' => $contact->channel, 'outcome' => $contact->outcome,
                    ])->all(),
                ],
            ]);
            $before = $case->status;
            $case->fill(['status' => 'referred', 'closure_reason' => null, 'updated_by' => $request->user()->id])->save();
            app(AuditTrail::class)->record('tenant', 'active_search.referral.issued', IssuedDocument::class, $document->id,
                null, [...$document->only(['id', 'school_id', 'enrollment_id', 'issued_by', 'issued_at']), 'legal_basis' => $document->referral_snapshot['legal_basis']]);
            app(AuditTrail::class)->record('tenant', 'active_search.case.referred', ActiveSearchCase::class, $case->id,
                ['status' => $before], ['status' => 'referred']);

            return $document;
        });

        return redirect()->route('school.active-search.document', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'matricula' => $matricula, 'documento' => $document->id,
        ])->with('status', 'Documento emitido. A entrega ao Conselho Tutelar deve ser realizada pela escola.');
    }

    public function document(Request $request, string $municipio, string $escola, string $matricula, string $documento, VerificationQrCode $qr): Response
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $entry = $this->enrollment($school, $matricula);
        $document = IssuedDocument::query()->where('kind', 'active_search_referral')
            ->where('school_id', $school->id)->where('enrollment_id', $entry->id)->findOrFail($documento);
        $verificationUrl = route('documents.verify', ['codigo' => $document->verification_code]);
        $qrSvg = $qr->svg($verificationUrl);
        app(AuditTrail::class)->record('tenant', 'active_search.referral.viewed', IssuedDocument::class, $document->id);

        $canIssueLegal = in_array('school_director', app(AttendanceCommunication::class)->roles($request->user(), $municipality, $school), true);

        return response()->view('active-search.document', compact('municipality', 'school', 'entry', 'document', 'verificationUrl', 'qrSvg', 'canIssueLegal'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function delivery(Request $request, string $municipio, string $escola, string $matricula, string $documento): RedirectResponse
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $input = $request->validate([
            'etapa' => ['required', Rule::in(['sent', 'received'])],
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'protocolo' => ['required_if:etapa,received', 'nullable', 'string', 'max:64', 'regex:/\\A[A-Za-z0-9][A-Za-z0-9.\\/_-]*\\z/D'],
        ]);
        DB::connection('tenant')->transaction(function () use ($request, $school, $matricula, $documento, $input): void {
            $entry = $this->enrollment($school, $matricula, true);
            $document = IssuedDocument::query()->where('kind', 'active_search_referral')->where('legal_trigger_key', AttendanceCommunication::LEGAL_TRIGGER)
                ->where('school_id', $school->id)->where('enrollment_id', $entry->id)->lockForUpdate()->findOrFail($documento);
            abort_if($document->revoked_at !== null, 403);
            if ($input['etapa'] === 'sent') {
                if ($document->sent_on !== null) {
                    if ($document->sent_on->toDateString() !== $input['data']) {
                        throw ValidationException::withMessages(['data' => 'O envio já foi registrado.']);
                    }

                    return;
                }
                if ($input['data'] < $document->issued_at->toDateString()) {
                    throw ValidationException::withMessages(['data' => 'A data deve ser igual ou posterior à emissão.']);
                }
                $document->fill(['sent_on' => $input['data'], 'sent_by' => $request->user()->id])->save();
            } else {
                if ($document->received_on !== null) {
                    if ($document->received_on->toDateString() !== $input['data'] || $document->receipt_protocol !== $input['protocolo']) {
                        throw ValidationException::withMessages(['data' => 'O recibo já foi registrado.']);
                    }

                    return;
                }
                if ($document->sent_on === null || $input['data'] < $document->sent_on->toDateString()) {
                    throw ValidationException::withMessages(['data' => 'Registre o envio antes do recibo.']);
                }
                $document->fill(['received_on' => $input['data'], 'received_by' => $request->user()->id, 'receipt_protocol' => $input['protocolo']])->save();
            }
            app(AuditTrail::class)->record('tenant', 'active_search.legal.'.$input['etapa'], IssuedDocument::class,
                $document->id, null, $document->only(['id', 'sent_on', 'sent_by', 'received_on', 'received_by']));
        });

        return redirect()->route('school.active-search.document', ['municipio' => $municipio, 'escola' => $escola, 'matricula' => $matricula, 'documento' => $documento])
            ->with('status', 'Providência registrada.');
    }

    public function revoke(Request $request, string $municipio, string $escola, string $matricula, string $documento): RedirectResponse
    {
        [$municipality, $school] = $this->managedSchool($request, $escola);
        $request->validate(['confirmar' => ['accepted']]);
        DB::connection('tenant')->transaction(function () use ($school, $matricula, $documento, $request): void {
            $entry = $this->enrollment($school, $matricula, true);
            $document = IssuedDocument::query()->where('kind', 'active_search_referral')
                ->where('school_id', $school->id)->where('enrollment_id', $entry->id)
                ->lockForUpdate()->findOrFail($documento);
            if ($document->legal_trigger_key !== null) {
                $this->requireDirector($request, $request->attributes->get('astuti.municipality'), $school);
                abort_if($document->sent_on !== null, 403, 'Ofício enviado exige conferência administrativa.');
            }
            if ($document->revoked_at !== null) {
                throw ValidationException::withMessages(['confirmar' => 'O encaminhamento já foi revogado.']);
            }
            $document->fill(['revoked_at' => now(), 'revoked_by' => $request->user()->id,
                'revoke_reason' => 'Documento invalidado pela gestão escolar.'])->save();
            app(AuditTrail::class)->record('tenant', 'active_search.referral.revoked', IssuedDocument::class,
                $document->id, ['revoked_at' => null], $document->only(['revoked_at', 'revoked_by']));
        });

        return redirect()->route('school.active-search.document', [
            'municipio' => $municipality->slug, 'escola' => $school->id, 'matricula' => $matricula, 'documento' => $documento,
        ])->with('status', 'Encaminhamento revogado. A consulta pública informa a revogação.');
    }

    private function managedSchool(Request $request, string $id): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($id);
        Gate::authorize('manageStudents', [$school, $municipality]);
        abort_unless(app(AttendanceCommunication::class)->roles($request->user(), $municipality, $school) !== [], 403);

        return [$municipality, $school];
    }

    private function requireDirector(Request $request, Municipality $municipality, School $school): void
    {
        abort_unless(in_array('school_director', app(AttendanceCommunication::class)->roles($request->user(), $municipality, $school), true)
            && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $request->user()->fresh()), 403);
    }

    private function openCase(StudentEnrollment $entry, string $actor): ActiveSearchCase
    {
        $case = ActiveSearchCase::query()->create([
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
            'school_year_id' => $entry->school_year_id, 'student_id' => $entry->student_id,
            'status' => 'open', 'opened_at' => now(), 'updated_by' => $actor,
        ]);
        app(AuditTrail::class)->record('tenant', 'active_search.case.saved', ActiveSearchCase::class, $case->id, null,
            $case->only(['id', 'status', 'opened_at', 'updated_by']));

        return $case;
    }

    private function enrollment(School $school, string $id, bool $lock = false): StudentEnrollment
    {
        return StudentEnrollment::query()->where('school_id', $school->id)
            ->with(['student', 'schoolYear', 'schoolClass'])
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
    }

    private function selectedYear(Request $request, $years): SchoolYearReference
    {
        $input = $request->validate(['ano' => ['nullable', 'integer', 'between:2024,2100']]);
        if (isset($input['ano']) && ! $years->contains('year', (int) $input['ano'])) {
            throw ValidationException::withMessages(['ano' => 'Ano letivo não cadastrado.']);
        }

        return SchoolYearReference::select($years, $input['ano'] ?? null, byNumber: true);
    }

    private function backToCase(string $municipio, string $escola, string $matricula): RedirectResponse
    {
        return redirect()->route('school.active-search.detail', compact('municipio', 'escola', 'matricula'));
    }
}
