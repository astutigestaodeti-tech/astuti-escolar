<?php

namespace App\Http\Controllers;

use App\Academics\GradeAccess;
use App\Academics\SchoolTranscriptBuilder;
use App\Academics\TranscriptAcademicSources;
use App\Attendance\AttendanceReview;
use App\Audit\AuditTrail;
use App\Documents\TranscriptFingerprint;
use App\Documents\TranscriptInstitution;
use App\Documents\TranscriptIssueOptions;
use App\Documents\VerificationCode;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Support\Qr\VerificationQrCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SchoolTranscriptController extends Controller
{
    public function index(
        Request $request, string $municipio, string $escola, string $aluno,
        SchoolTranscriptBuilder $builder,
    ): Response {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        $latest = $builder->latestEnrollment($student);
        $lastSchool = $latest?->school_id === $school->id;
        $municipal = app(GradeAccess::class)->isMunicipalManager($request->user(), $municipality);
        $data = $builder->forStudent($student, $municipality, $lastSchool || $municipal ? null : $school->id, $request->user(), $school);
        if ($latest === null) {
            $year = $builder->latestYear($student);
            $key = $year !== null && ($municipal || in_array($year, array_column($data['previewYears'], 'year'), true)) ? $year : 'Percurso';
            $data['warnings'][$key][] = $year === null
                ? 'Não há vínculo em ano letivo não planejado para identificar a escola emissora.'
                : 'Não foi possível identificar o último vínculo escolar. Confira as transferências.';
        }
        $documents = IssuedDocument::query()->where('kind', 'school_transcript')
            ->where('student_id', $student->id)->where('school_id', $school->id)
            ->with('successor')->orderByDesc('issued_at')->get();

        $attendanceReview = app(AttendanceReview::class)->flagged(IssuedDocument::class, AttendanceReview::TRANSCRIPT, $documents->pluck('id'));
        $allocationReview = app(AttendanceReview::class)->flagged(IssuedDocument::class, AttendanceReview::ALLOCATION_TRANSCRIPT, $documents->pluck('id'));

        return response()->view('transcripts.index', [
            'municipality' => $municipality,
            'school' => $school,
            'student' => $student,
            'data' => $data,
            'documents' => $documents,
            'attendanceReview' => $attendanceReview,
            'allocationReview' => $allocationReview,
            'canPrepare' => $lastSchool && $this->canWrite($request, $municipality->id, $school->id),
            'canIssue' => $lastSchool && $this->canWrite($request, $municipality->id, $school->id, true),
            'signers' => TranscriptIssueOptions::signers($school),
            'standardNotes' => TranscriptIssueOptions::activeNotes(),
            'hasRetained' => collect($data['years'])->contains(fn (array $year): bool => TranscriptIssueOptions::retained($year)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function savePrevious(
        Request $request, string $municipio, string $escola, string $aluno,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        abort_unless($this->canWrite($request, $municipality->id, $school->id)
            && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id, 403);
        $input = $request->validate([
            'record' => ['nullable', 'uuid'],
            'expected_revision' => ['required_with:record', 'nullable', 'integer', 'min:1'],
            'revision_reason' => ['required_with:record', 'nullable', 'string', 'min:10', 'max:500'],
            'source_type' => ['nullable', 'required_with:source_reference', 'in:historico,declaracao,ata,outro'],
            'source_reference' => ['nullable', 'required_with:source_type', 'string', 'max:250'],
            'original_scale' => ['nullable', 'string', 'max:120'],
            'workload_hours' => ['nullable', 'string', 'regex:/\A[0-9]{1,5}(?:[,.][0-9]{1,2})?\z/D'],
            'year' => ['required', 'integer', 'between:1900,2200'],
            'stage' => ['required', 'string', 'min:2', 'max:120'],
            'school' => ['required', 'string', 'min:2', 'max:180'],
            'city' => ['required', 'string', 'min:2', 'max:120'],
            'state' => ['required', 'string', 'size:2', 'regex:/\A[A-Za-z]{2}\z/D'],
            'result' => ['required', 'string', 'min:2', 'max:100'],
            'frequency' => ['nullable', 'string', 'regex:/\A(?:100(?:[,.]0)?|[0-9]{1,2}(?:[,.][0-9])?)\z/D'],
            'grades' => ['nullable', 'array', 'max:20'],
            'grades.*.name' => ['nullable', 'string', 'max:120'],
            'grades.*.value' => ['nullable', 'string', 'max:50'],
        ]);
        $grades = [];
        foreach ($input['grades'] ?? [] as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));
            if ($name === '' && $value === '') {
                continue;
            }
            if ($name === '' || $value === '') {
                throw ValidationException::withMessages(['grades' => 'Informe componente e nota ou conceito, ou deixe ambos em branco.']);
            }
            if (isset($grades[$name])) {
                throw ValidationException::withMessages(['grades' => 'Cada componente deve aparecer apenas uma vez.']);
            }
            $grades[$name] = $value;
        }

        $year = (int) $input['year'];
        DB::connection('tenant')->transaction(function () use ($request, $student, $school, $municipality, $input, $grades, $year): void {
            Student::query()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canWrite($request, $municipality->id, $school->id)
                && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id, 403);
            $record = isset($input['record']) ? StudentPriorSchoolYear::query()
                ->where('student_id', $student->id)->lockForUpdate()->findOrFail($input['record']) : null;
            if ($record !== null) {
                $this->assertExpectedRevision($record, (int) $input['expected_revision']);
            }

            $duplicate = StudentPriorSchoolYear::query()->where('student_id', $student->id)
                ->where('school_year', $year)
                ->when($record !== null, fn ($q) => $q->where('id', '<>', $record->id))
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['year' => 'Já existe ano anterior com esse ano. Edite o registro existente em vez de cadastrar outro.']);
            }

            $values = [
                'school_year' => $year,
                'school_stage' => trim($input['stage']),
                'school_name' => trim($input['school']),
                'city' => trim($input['city']),
                'state' => strtoupper($input['state']),
                'result' => trim($input['result']),
                'attendance_percent' => isset($input['frequency']) && $input['frequency'] !== ''
                    ? number_format((float) str_replace(',', '.', $input['frequency']), 1, '.', '') : null,
                'component_grades' => $grades,
                'source_type' => $input['source_type'] ?? null,
                'source_reference' => $input['source_reference'] ?? null,
                'original_scale' => $input['original_scale'] ?? null,
                'workload_hours' => isset($input['workload_hours']) ? str_replace(',', '.', $input['workload_hours']) : null,
                'revision_reason' => $record === null ? null : trim($input['revision_reason']),
                'revision_author_name' => $request->user()->name,
                'confirmed_by' => null,
                'confirmed_at' => null,
                'updated_by' => $request->user()->id,
            ];
            $before = $record === null ? null : $this->priorAuditMetadata($record);

            if ($record === null) {
                $record = StudentPriorSchoolYear::query()->create([
                    'id' => (string) Str::uuid(),
                    'student_id' => $student->id,
                    'recorded_by' => $request->user()->id,
                    ...$values,
                ]);
            } else {
                // UPDATE mesmo quando os dados são iguais: todo salvamento gera revisão.
                $record->fill($values);
                $record->revision_number = $record->revision_number + 1;
                $record->save();
            }

            $record->refresh();
            app(AuditTrail::class)->record('tenant',
                $before === null ? 'school_transcript.prior.created' : 'school_transcript.prior.updated',
                StudentPriorSchoolYear::class, $record->id,
                $before, [
                    ...$this->priorAuditMetadata($record),
                    'grades_changed' => true,
                ]);
        });

        return redirect()->route('school.students.transcripts.index', $this->params($municipality->slug, $school->id, $student->id))
            ->with('status', 'Ano anterior registrado e auditado.');
    }

    public function archivePrevious(
        Request $request, string $municipio, string $escola, string $aluno, string $registro,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        abort_unless($this->canWrite($request, $municipality->id, $school->id)
            && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id, 403);
        $input = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'expected_revision' => ['required', 'integer', 'min:1'],
        ]);
        $reason = trim($input['reason']);

        DB::connection('tenant')->transaction(function () use ($request, $student, $school, $municipality, $registro, $reason, $input): void {
            Student::query()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canWrite($request, $municipality->id, $school->id)
                && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id, 403);
            $prior = StudentPriorSchoolYear::query()->where('student_id', $student->id)
                ->lockForUpdate()->findOrFail($registro);
            $this->assertExpectedRevision($prior, (int) $input['expected_revision']);
            $before = $this->priorAuditMetadata($prior);
            $prior->forceFill([
                'revision_reason' => $reason,
                'revision_author_name' => $request->user()->name,
                'updated_by' => $request->user()->id,
                'deleted_at' => now(),
                'deleted_by' => $request->user()->id,
                'deletion_reason' => $reason,
            ])->save();
            $prior->refresh();
            app(AuditTrail::class)->record('tenant', 'school_transcript.prior.archived',
                StudentPriorSchoolYear::class, $prior->id,
                $before, $this->priorAuditMetadata($prior));
        });

        return redirect()->route('school.students.transcripts.index', $this->params($municipality->slug, $school->id, $student->id))
            ->with('status', 'Ano anterior arquivado com justificativa. O histórico emitido anteriormente permanece inalterado.');
    }

    public function confirmPrevious(
        Request $request, string $municipio, string $escola, string $aluno, string $registro,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        abort_unless($this->canWrite($request, $municipality->id, $school->id, true)
            && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id, 403);
        $input = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'],
            'confirmation' => ['accepted'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        DB::connection('tenant')->transaction(function () use ($request, $student, $school, $municipality, $registro, $input): void {
            Student::query()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canWrite($request, $municipality->id, $school->id, true)
                && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id, 403);
            $prior = StudentPriorSchoolYear::query()->where('student_id', $student->id)
                ->lockForUpdate()->findOrFail($registro);
            $this->assertExpectedRevision($prior, (int) $input['expected_revision']);
            if ($prior->confirmed_at !== null) {
                throw ValidationException::withMessages(['confirmation' => 'Esta revisão já foi conferida pela direção.']);
            }
            $before = $this->priorAuditMetadata($prior);
            $prior->forceFill([
                'confirmed_by' => $request->user()->id,
                'confirmed_at' => now(),
                'revision_reason' => trim($input['reason']),
                'revision_author_name' => $request->user()->name,
                'updated_by' => $request->user()->id,
            ])->save();
            $prior->refresh();
            app(AuditTrail::class)->record('tenant', 'school_transcript.prior.confirmed',
                StudentPriorSchoolYear::class, $prior->id,
                $before, $this->priorAuditMetadata($prior));
        });

        return redirect()->route('school.students.transcripts.index', $this->params($municipality->slug, $school->id, $student->id))
            ->with('status', 'Ano anterior conferido pela direção e auditado.');
    }

    private function priorAuditMetadata(StudentPriorSchoolYear $record): array
    {
        return [
            ...$record->only(['school_year', 'revision_number', 'deleted_at']),
            'source_identified' => $record->source_type !== null,
            'confirmed' => $record->confirmed_at !== null,
        ];
    }

    private function assertExpectedRevision(StudentPriorSchoolYear $record, int $expected): void
    {
        if ($record->revision_number !== $expected) {
            throw ValidationException::withMessages(['expected_revision' => 'Este ano foi alterado por outra pessoa. Reabra a ficha, confira a revisão atual e tente novamente.']);
        }
    }

    public function issue(
        Request $request, string $municipio, string $escola, string $aluno,
        SchoolTranscriptBuilder $builder, ?string $documento = null,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        abort_unless($this->canWrite($request, $municipality->id, $school->id, true), 403);
        $input = $request->validate([
            'observations' => ['nullable', 'string', 'max:2000'],
            'operation_id' => ['required', 'uuid'],
            'reason' => $documento === null ? ['prohibited'] : ['required', 'string', 'min:10', 'max:500'],
        ]);
        $reason = $documento === null ? null : trim($input['reason']);
        $input['operation_id'] = strtolower($input['operation_id']);
        $options = TranscriptIssueOptions::fromRequest($request, $school);

        $document = DB::connection('tenant')->transaction(function () use (
            $request, $student, $school, $municipality, $builder, $input, $documento, $reason, $options,
        ): IssuedDocument {
            // Serializa reenvios inclusive quando a chave é usada fora do escopo.
            DB::connection('tenant')->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['school_transcript:'.$input['operation_id']]);
            $student = Student::query()->whereKey($student->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->canWrite($request, $municipality->id, $school->id, true), 403);
            $existing = IssuedDocument::query()->where('transcript_operation_id', $input['operation_id'])->first();
            if ($existing !== null) {
                abort_unless($existing->kind === 'school_transcript' && $existing->student_id === $student->id
                    && $existing->school_id === $school->id && $existing->issued_by === $request->user()->id, 403);
                if ($existing->previous_transcript_id !== $documento || $existing->transcript_revision_reason !== $reason
                    || $existing->transcript_snapshot['observations'] !== trim((string) ($input['observations'] ?? ''))
                    || ! TranscriptIssueOptions::same($existing->transcript_snapshot['issue_options'] ?? TranscriptIssueOptions::DEFAULTS, $options)) {
                    throw ValidationException::withMessages(['operation_id' => 'Esta chave de emissão já foi usada com outros dados. Reabra o formulário.']);
                }

                return $existing;
            }
            $previous = $documento === null ? null : IssuedDocument::query()->where('kind', 'school_transcript')
                ->where('school_id', $school->id)->where('student_id', $student->id)->lockForUpdate()->findOrFail($documento);
            if ($previous !== null && ($previous->revoked_at !== null || $previous->successor()->exists())) {
                throw ValidationException::withMessages(['reason' => 'Via revogada ou já substituída. Consulte a versão vigente.']);
            }
            $builder->lockSources($student);
            $enrollment = $builder->latestEnrollment($student);
            if ($enrollment === null) {
                throw ValidationException::withMessages(['observations' => 'Não foi possível identificar o último vínculo escolar. Resolva as pendências do percurso.']);
            }
            abort_unless($enrollment->school_id === $school->id
                && $this->canWrite($request, $municipality->id, $school->id, true), 403);

            $school = School::query()->whereKey($school->id)->sharedLock()->firstOrFail();
            $history = $builder->forStudent($student, $municipality, null, $request->user(), $school);
            if ($history['warnings'] !== []) {
                $boundaryWarnings = collect($history['warnings'])->flatten()
                    ->filter(fn (string $warning): bool => str_starts_with($warning, TranscriptAcademicSources::BOUNDARY_WARNING_PREFIX))
                    ->unique()->implode(' ');
                throw ValidationException::withMessages(['observations' => trim('Resolva as pendências do percurso por ano antes de emitir o histórico definitivo. '.$boundaryWarnings)]);
            }
            if ($builder->stage($enrollment)['state'] !== 'included' || $history['years'] === []) {
                throw ValidationException::withMessages(['observations' => 'Não há anos concluídos ou anteriores e vínculo emissor elegível no Ensino Fundamental ou EJA.']);
            }

            $years = $history['years'];
            if ($options['omit_retained']) {
                $years = array_values(array_filter($years, fn (array $year): bool => ! TranscriptIssueOptions::retained($year)));
                if ($years === []) {
                    throw ValidationException::withMessages(['omit_retained' => 'Sem os anos com retenção não sobra ano para listar. Desmarque a opção.']);
                }
            }
            $snapshot = [
                'header' => [
                    'municipality' => $municipality->legal_name,
                    'issuer_school' => $school->name,
                    'issuer_inep' => $school->inep_code,
                    'student' => $student->full_name,
                    'birth_date' => $student->birth_date?->format('d/m/Y'),
                    'birthplace' => $student->birthplace_city,
                    'birth_state' => $student->birthplace_state,
                    'ra' => $student->ra,
                    // O schema atual não registra INEP do aluno: nunca inventar.
                    'student_inep' => $student->inep_code ?? null,
                ],
                'institution' => TranscriptIssueOptions::applySigners(TranscriptInstitution::capture($school, $municipality->slug), $options['signers']),
                'template_version' => TranscriptInstitution::TEMPLATE_VERSION,
                'years' => $years,
                'in_progress' => $history['inProgress'],
                'in_progress_rows' => $history['inProgressRows'],
                'title' => 'Histórico escolar - Ensino Fundamental e EJA',
                'observations' => trim((string) ($input['observations'] ?? '')),
                'standard_observations' => TranscriptIssueOptions::noteTexts($options['standard_note_ids']),
                'retained_years_omitted' => $options['omit_retained'] && count($years) !== count($history['years']),
                'issue_options' => $options,
            ];
            $fingerprint = TranscriptFingerprint::fromSnapshot($snapshot);

            for ($attempt = 0; $attempt < 12; $attempt++) {
                $code = VerificationCode::generate();
                if (IssuedDocument::query()->where('verification_code', $code)->exists()) {
                    continue;
                }

                $document = IssuedDocument::query()->create([
                    'id' => (string) Str::uuid(),
                    'kind' => 'school_transcript',
                    'student_id' => $student->id,
                    'school_id' => $school->id,
                    'enrollment_id' => $enrollment->id,
                    'verification_code' => $code,
                    'issued_by' => $request->user()->id,
                    'issued_at' => now(),
                    'snapshot_student_name' => $student->full_name,
                    'snapshot_school_name' => $school->name,
                    'snapshot_municipality_name' => $municipality->legal_name,
                    'snapshot_school_year' => (int) $enrollment->schoolYear->year,
                    'snapshot_stage' => $builder->stage($enrollment)['label'],
                    'transcript_snapshot' => $snapshot,
                    'transcript_sha256' => $fingerprint,
                    'transcript_version' => $previous === null ? 1 : $previous->versionNumber() + 1,
                    'previous_transcript_id' => $previous?->id,
                    'transcript_revision_reason' => $reason,
                    'transcript_operation_id' => $input['operation_id'],
                ]);
                app(AuditTrail::class)->record('tenant', $previous === null ? 'school_transcript.issued' : 'school_transcript.rectified',
                    IssuedDocument::class, $document->id,
                    $previous?->only(['id', 'transcript_version']),
                    [...$document->only(['id', 'student_id', 'school_id', 'enrollment_id', 'issued_at', 'transcript_version', 'previous_transcript_id']),
                        'reason_changed' => $previous !== null]);

                return $document;
            }

            throw new RuntimeException('Não foi possível gerar código único para o histórico escolar.');
        }, 3);

        return redirect()->route('school.students.transcripts.show', [
            ...$this->params($municipality->slug, $school->id, $student->id), 'documento' => $document->id,
        ])->with('status', $documento === null ? 'Histórico emitido com snapshot imutável e código de verificação.' : 'Retificação emitida; via anterior substituída.');
    }

    public function show(
        Request $request, string $municipio, string $escola, string $aluno, string $documento,
        VerificationQrCode $qr,
    ): Response {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        $document = IssuedDocument::query()->where('kind', 'school_transcript')
            ->where('school_id', $school->id)->where('student_id', $student->id)
            ->findOrFail($documento);
        $verificationUrl = route('documents.verify', ['codigo' => $document->verification_code]);
        $qrSvg = str_replace('QR Code para verificar a declaração de matrícula', 'QR Code para verificar o histórico escolar', $qr->svg($verificationUrl));
        abort_unless(hash_equals($document->transcript_sha256, TranscriptFingerprint::fromSnapshot($document->transcript_snapshot)), 500);
        $templateVersion = $document->transcript_snapshot['template_version'] ?? null;
        abort_unless(in_array($templateVersion, [null, 1, 2], true), 500);
        $view = $templateVersion === 2 ? 'transcripts.show-v2' : 'transcripts.show';
        $document->load(['predecessor', 'successor']);
        $canRevoke = $this->canWrite($request, $municipality->id, $school->id, true)
            && $document->revoked_at === null && $document->successor === null;
        $canRectify = $canRevoke && app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->school_id === $school->id;

        app(AuditTrail::class)->record('tenant', 'school_transcript.viewed', IssuedDocument::class, $document->id, null, [
            ...$document->only(['id', 'school_id', 'snapshot_school_year']),
            'transcript_version' => $document->versionNumber(),
        ]);

        $signers = $canRectify ? TranscriptIssueOptions::signers($school) : [];
        $standardNotes = $canRectify ? TranscriptIssueOptions::activeNotes() : collect();
        $hasRetained = $canRectify && ($document->transcript_snapshot['retained_years_omitted'] ?? false
            || collect($document->transcript_snapshot['years'])->contains(fn (array $year): bool => TranscriptIssueOptions::retained($year)));

        return response()->view($view, compact(
            'municipality', 'school', 'student', 'document', 'verificationUrl', 'qrSvg', 'canRevoke', 'canRectify',
            'signers', 'standardNotes', 'hasRetained',
        ))->header('Cache-Control', 'private, no-store');
    }

    public function revoke(
        Request $request, string $municipio, string $escola, string $aluno, string $documento,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent($request, $escola, $aluno);
        abort_unless($this->canWrite($request, $municipality->id, $school->id, true), 403);
        $reason = trim($request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']])['reason']);

        DB::connection('tenant')->transaction(function () use ($request, $school, $student, $documento, $reason): void {
            $document = IssuedDocument::query()->where('kind', 'school_transcript')
                ->where('school_id', $school->id)->where('student_id', $student->id)
                ->lockForUpdate()->findOrFail($documento);
            if ($document->revoked_at !== null || $document->successor()->exists()) {
                throw ValidationException::withMessages(['reason' => 'Via revogada ou substituída não pode ser revogada novamente.']);
            }
            $document->forceFill([
                'revoked_at' => now(), 'revoked_by' => $request->user()->id,
                'revoke_reason' => $reason,
            ])->save();
            app(AuditTrail::class)->record('tenant', 'school_transcript.revoked',
                IssuedDocument::class, $document->id,
                ['revoked_at' => null],
                [...$document->only(['id', 'revoked_at', 'revoked_by']), 'reason_changed' => true]);
        });

        return redirect()->route('school.students.transcripts.show', [
            ...$this->params($municipality->slug, $school->id, $student->id), 'documento' => $documento,
        ])->with('status', 'Histórico revogado. O código de verificação continuará indicando a revogação.');
    }

    private function authorizedStudent(Request $request, string $schoolId, string $studentId): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);
        Gate::authorize('manageStudents', [$school, $municipality]);
        $student = Student::query()->whereHas('enrollments', fn ($q) => $q->where('school_id', $school->id))
            ->findOrFail($studentId);

        return [$municipality, $school, $student];
    }

    private function canWrite(Request $request, string $municipalityId, string $schoolId, bool $directorOnly = false): bool
    {
        if ($request->user()?->status !== 'active') {
            return false;
        }

        // A gestão municipal só consulta, inclusive com vínculos de papéis acumulados.
        if (DB::connection('platform')->table('memberships')
            ->where('user_id', $request->user()->id)->where('municipality_id', $municipalityId)
            ->where('status', 'active')->where('role', 'municipal_manager')->exists()) {
            return false;
        }

        return DB::connection('platform')->table('memberships as membership')
            ->join('school_scopes as scope', 'scope.membership_id', '=', 'membership.id')
            ->where('membership.user_id', $request->user()->id)
            ->where('membership.municipality_id', $municipalityId)
            ->where('membership.status', 'active')
            ->whereIn('membership.role', $directorOnly ? ['school_director'] : ['school_secretary', 'school_director'])
            ->where('scope.school_id', $schoolId)->exists();
    }

    private function params(string $municipio, string $escola, string $aluno): array
    {
        return compact('municipio', 'escola', 'aluno');
    }
}
