<?php

namespace App\Http\Controllers;

use App\Academics\RenewalStage;
use App\Academics\SchoolYearWriteGuard;
use App\Address\BrazilianStates;
use App\Attendance\AttendanceReview;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\TwoFactorSession;
use App\Students\DuplicateStudents;
use App\Students\EnrollmentAdmission;
use App\Students\StudentIdentityConflict;
use App\Validation\Cpf;
use App\Validation\IdentityDocuments;
use App\Validation\SedRa;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Inclusão e alteração manual de alunos pela secretaria da escola.
 *
 * Gravações exigem permissão de gestão na escola e o segundo fator confirmado
 * (middleware nas rotas POST/PUT). Toda gravação é auditada pelos eventos do
 * modelo, na mesma transação: sem auditoria, nada é gravado.
 */
class StudentRecordController extends Controller
{
    private const NAME_RULES = ['required', 'string', 'min:5', 'max:180', 'regex:/\A\p{L}[\p{L}\p{M}\' .-]*\z/u'];

    private const BIRTH_RULES = ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:today'];

    private const ADDRESS_FIELDS = ['address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state', 'postal_code', 'residence_zone'];

    private const ADDRESS_RULES = [
        'address_street' => ['nullable', 'string', 'max:180'],
        'address_number' => ['nullable', 'string', 'max:20'],
        'address_complement' => ['nullable', 'string', 'max:180'],
        'address_city' => ['nullable', 'string', 'max:120'],
        'address_state' => ['nullable', 'string', 'size:2', BrazilianStates::VALIDATION_RULE],
        'address_district' => ['nullable', 'string', 'max:120'],
        'postal_code' => ['nullable', 'string', 'regex:/\\A\\d{5}-\\d{3}\\z/'],
        'residence_zone' => ['nullable', 'in:urban,rural'],
    ];

    /** Dados do Censo Escolar (Educacenso), todos opcionais. */
    private const CENSUS_FIELDS = ['social_name', 'sex', 'race_color', 'nationality', 'birthplace_city', 'birthplace_state', 'cpf'];

    /** Documentos opcionais: RG e certidão de nascimento. */
    private const DOCUMENT_FIELDS = ['rg_number', 'rg_issuer', 'rg_state', 'rg_issued_at', 'birth_certificate'];

    public const SEX_LABELS = ['female' => 'Feminino', 'male' => 'Masculino'];

    public const RACE_LABELS = ['branca' => 'Branca', 'preta' => 'Preta', 'parda' => 'Parda', 'amarela' => 'Amarela', 'indigena' => 'Indígena', 'nao_declarada' => 'Não declarada'];

    public const NATIONALITY_LABELS = ['brasileira' => 'Brasileira', 'naturalizada' => 'Brasileira nascida no exterior ou naturalizada', 'estrangeira' => 'Estrangeira'];

    private const VALIDATION_MESSAGES = [
        'birth_date.before_or_equal' => 'A data de nascimento não pode ser no futuro.',
        'social_name.regex' => 'O nome social aceita letras, espaços, apóstrofo, ponto e hífen.',
        'sex.in' => 'Selecione o sexo na lista.',
        'race_color.in' => 'Selecione a cor/raça na lista. Se a família não declarou, escolha "Não declarada".',
        'nationality.in' => 'Selecione a nacionalidade na lista.',
        'birthplace_state.in' => 'Selecione a UF da naturalidade.',
        'birthplace_state.size' => 'Selecione a UF da naturalidade.',
        'ra.max' => 'RA fora do padrão da SED: tem caracteres demais. Exemplo: '.SedRa::EXAMPLE.'.',
        'postal_code.regex' => 'Informe o CEP no formato 00000-000.',
        'address_state.in' => 'Selecione uma UF válida.',
        'address_state.size' => 'Selecione uma UF válida.',
        'residence_zone.in' => 'Selecione a zona de residência: Urbana ou Rural.',
        'rg_number.regex' => 'O RG aceita só números (e o X final, quando houver). Exemplo: 12.345.678-9.',
        'rg_issuer.regex' => 'O órgão emissor aceita só letras. Exemplo: SSP.',
        'rg_state.in' => 'Selecione a UF do RG.',
        'rg_state.size' => 'Selecione a UF do RG.',
        'rg_issued_at.before_or_equal' => 'A data de expedição do RG não pode ser no futuro.',
        'rg_issued_at.date' => 'Informe a data de expedição do RG.',
    ];

    private const VALIDATION_ATTRIBUTES = [
        'ra' => 'RA',
        'address_street' => 'Logradouro',
        'address_number' => 'Número',
        'address_complement' => 'Complemento',
        'address_city' => 'Cidade',
        'address_state' => 'Estado (UF)',
        'address_district' => 'Bairro',
        'postal_code' => 'CEP',
        'residence_zone' => 'Zona de residência',
        'social_name' => 'Nome social',
        'sex' => 'Sexo',
        'race_color' => 'Cor/raça',
        'nationality' => 'Nacionalidade',
        'birthplace_city' => 'Cidade de nascimento',
        'birthplace_state' => 'UF de nascimento',
        'cpf' => 'CPF',
        'rg_number' => 'RG',
        'rg_issuer' => 'Órgão emissor',
        'rg_state' => 'UF do RG',
        'rg_issued_at' => 'Data de expedição do RG',
        'birth_certificate' => 'Certidão de nascimento',
    ];

    public function create(Request $request, string $municipio, string $escola): View|RedirectResponse
    {
        [$municipality, $school] = $this->authorizeSchool($request, $escola);

        if ($redirect = $this->requireTwoFactor($request)) {
            return $redirect;
        }

        return view('students.form', [
            'municipality' => $municipality,
            'school' => $school,
            'student' => null,
            'enrollment' => null,
            'years' => $this->openYears(),
            'classes' => $this->classesOf($school),
        ]);
    }

    public function store(Request $request, string $municipio, string $escola): RedirectResponse
    {
        [$municipality, $school] = $this->authorizeSchool($request, $escola);

        $request->merge([
            'full_name' => $this->normalizeName($request->input('full_name')),
            'ra' => $this->normalizeRa($request->input('ra')),
        ]);
        $this->normalizeAddressInput($request);
        $this->normalizeCensusInput($request);
        $data = $request->validate([
            'full_name' => self::NAME_RULES,
            'birth_date' => self::BIRTH_RULES,
            'ra' => ['nullable', 'string', 'max:32', new SedRa],
            ...self::ADDRESS_RULES,
            ...$this->censusRules(),
            'school_class_id' => ['nullable', 'uuid'],
            'inep_stage_code' => ['nullable', 'integer', Rule::in(array_keys(RenewalStage::INEP))],
            'school_year_id' => ['required', 'uuid'],
            'started_at' => ['nullable', 'date_format:Y-m-d'],
            'confirmar_duplicidade' => ['nullable', 'boolean'],
        ], self::VALIDATION_MESSAGES, self::VALIDATION_ATTRIBUTES);

        $this->assertRaAvailable($data['ra'] ?? null);
        $this->assertCpfAvailable($data['cpf'] ?? null);

        $year = SchoolYear::query()->where('status', '!=', 'completed')->find($data['school_year_id']);
        if ($year === null) {
            throw ValidationException::withMessages(['school_year_id' => 'Escolha um ano letivo em andamento ou planejado.']);
        }

        $this->assertClassMatches($data['school_class_id'] ?? null, $school, $year->id);

        if (! empty($data['started_at'])
            && ($data['started_at'] < $year->start_date->format('Y-m-d') || $data['started_at'] > $year->end_date->format('Y-m-d'))) {
            throw ValidationException::withMessages(['started_at' => 'A data de início precisa estar dentro do ano letivo escolhido.']);
        }

        // Nome e nascimento iguais podem ser a mesma criança: nunca fundir
        // automaticamente, mas exigir que a pessoa confirme conscientemente.
        $duplicateMessage = 'Já existe no município um aluno com o mesmo nome'.(empty($data['birth_date']) ? '' : ' e data de nascimento igual ou em branco')
            .'. Confira antes de continuar. Se for outra pessoa, marque a confirmação e salve de novo.';
        $confirmed = $request->boolean('confirmar_duplicidade');
        if (! $confirmed && DuplicateStudents::exists($data['full_name'], $data['birth_date'] ?? null)) {
            return back()->withInput()->with('possivel_duplicidade', true)->withErrors(['full_name' => $duplicateMessage]);
        }

        try {
            $student = DB::connection('tenant')->transaction(function () use ($data, $school, $year, $confirmed, $duplicateMessage): Student {
                // Clique duplo ou duas abas: a trava por nome faz o segundo envio esperar o primeiro
                // e encontrá-lo. Mesmo com a confirmação de homônimo, o mesmo aluno não entra duas
                // vezes na mesma escola e ano em menos de 10 minutos.
                app(EnrollmentAdmission::class)->lockIdentityCreation();
                DuplicateStudents::lock($data['full_name']);
                SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $year->id)
                    ->whereIn('id', array_filter([$data['school_class_id'] ?? null]))->orderBy('id')->lockForUpdate()->get(['id']);
                $year = app(SchoolYearWriteGuard::class)->lock($year->id, allowPlanned: true);
                if (! $confirmed && DuplicateStudents::exists($data['full_name'], $data['birth_date'] ?? null)) {
                    throw ValidationException::withMessages(['full_name' => $duplicateMessage]);
                }
                if ($this->sameSchoolJustNow($data['full_name'], $data['birth_date'] ?? null, $school->id, $year->id)) {
                    throw ValidationException::withMessages(['full_name' => 'Este aluno acabou de ser cadastrado nesta escola (o formulário foi enviado duas vezes). Abra a lista de alunos para conferir.']);
                }
                $this->assertOpenAllocation([$data['school_class_id'] ?? null], $year->id);
                $this->assertClassMatches($data['school_class_id'] ?? null, $school, $year->id);
                $code = $this->validatedStageCode($data['school_class_id'] ?? null, $data['inep_stage_code'] ?? null, $school, $year->id);
                $student = Student::query()->create([
                    'id' => (string) Str::uuid(),
                    'full_name' => $data['full_name'],
                    'birth_date' => $data['birth_date'] ?? null,
                    'ra' => $data['ra'] ?? null,
                    'address_street' => $data['address_street'] ?? null,
                    'address_number' => $data['address_number'] ?? null,
                    'address_complement' => $data['address_complement'] ?? null,
                    'address_city' => $data['address_city'] ?? null,
                    'address_state' => $data['address_state'] ?? null,
                    ...array_map(fn (string $field): mixed => $data[$field] ?? null, array_combine([...self::CENSUS_FIELDS, ...self::DOCUMENT_FIELDS], [...self::CENSUS_FIELDS, ...self::DOCUMENT_FIELDS])),
                    'address_district' => $data['address_district'] ?? null,
                    'postal_code' => $data['postal_code'] ?? null,
                    'residence_zone' => $data['residence_zone'] ?? null,
                ]);

                $enrollment = app(EnrollmentAdmission::class)->create([
                    'id' => (string) Str::uuid(),
                    'student_id' => $student->id,
                    'school_id' => $school->id,
                    'school_year_id' => $year->id,
                    'school_class_id' => $data['school_class_id'] ?? null,
                    'inep_stage_code' => $code,
                    'status' => 'active',
                    'started_at' => $data['started_at'] ?? null,
                ]);
                if ($code !== null) {
                    app(AuditTrail::class)->record('tenant', 'enrollment.inep_stage.changed', StudentEnrollment::class, $enrollment->id, null, $enrollment->only(['id', 'school_id', 'school_year_id', 'school_class_id']));
                }

                return $student;
            });
        } catch (QueryException $exception) {
            StudentIdentityConflict::rethrow($exception);
        }

        return redirect()
            ->route('school.students.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id])
            ->with('status', 'Aluno cadastrado e matriculado nesta escola.');
    }

    public function edit(Request $request, string $municipio, string $escola, string $aluno): View|RedirectResponse
    {
        [$municipality, $school] = $this->authorizeSchool($request, $escola);
        $student = $this->activeStudentOf($school)->findOrFail($aluno);
        $query = $this->activeEnrollmentOf($school, $student->id);
        $selection = $request->validate(['matricula' => ['nullable', 'uuid']]);
        if (! empty($selection['matricula'])) {
            $query->whereKey($selection['matricula']);
        }
        $enrollment = $query->with('schoolYear')->firstOrFail();

        if ($redirect = $this->requireTwoFactor($request)) {
            return $redirect;
        }

        return view('students.form', [
            'municipality' => $municipality,
            'school' => $school,
            'student' => $student,
            'enrollment' => $enrollment,
            'studentVersion' => $student->row_token,
            'enrollmentVersion' => $enrollment->row_token,
            'years' => collect(),
            'classes' => $this->classesOf($school, $enrollment->school_year_id, $enrollment->school_class_id),
        ]);
    }

    public function update(Request $request, string $municipio, string $escola, string $aluno): RedirectResponse
    {
        [$municipality, $school] = $this->authorizeSchool($request, $escola);
        $this->activeStudentOf($school)->findOrFail($aluno);

        $raSubmitted = $request->exists('ra');
        $addressFieldsSubmitted = array_values(array_filter(
            [...self::ADDRESS_FIELDS, ...self::CENSUS_FIELDS, ...self::DOCUMENT_FIELDS],
            fn (string $field): bool => $request->exists($field),
        ));
        $request->merge([
            'full_name' => $this->normalizeName($request->input('full_name')),
            'ra' => $this->normalizeRa($request->input('ra')),
        ]);
        $this->normalizeAddressInput($request);
        $this->normalizeCensusInput($request);
        $data = $request->validate([
            'full_name' => self::NAME_RULES,
            'birth_date' => self::BIRTH_RULES,
            'ra' => ['nullable', 'string', 'max:32', new SedRa],
            ...self::ADDRESS_RULES,
            ...$this->censusRules(),
            'school_class_id' => ['nullable', 'uuid'],
            'inep_stage_code' => ['nullable', 'integer', Rule::in(array_keys(RenewalStage::INEP))],
            'enrollment_id' => [($request->exists('school_class_id') || $request->exists('inep_stage_code')) ? 'required' : 'nullable', 'uuid'],
            'versao_matricula' => [($request->exists('school_class_id') || $request->exists('inep_stage_code')) ? 'required' : 'nullable', 'string', 'max:40'],
            'versao' => ['required', 'string', 'max:40'],
        ], self::VALIDATION_MESSAGES, self::VALIDATION_ATTRIBUTES);

        if ($raSubmitted) {
            $this->assertRaAvailable($data['ra'] ?? null, $aluno);
        }
        if ($request->exists('cpf')) {
            $this->assertCpfAvailable($data['cpf'] ?? null, $aluno);
        }

        try {
            $changed = DB::connection('tenant')->transaction(function () use ($aluno, $school, $data, $request, $raSubmitted, $addressFieldsSubmitted): bool {
                $enrollmentQuery = $this->activeEnrollmentOf($school, $aluno);
                if (! empty($data['enrollment_id'])) {
                    $enrollmentQuery->whereKey($data['enrollment_id']);
                }
                $preview = null;
                if ($request->exists('school_class_id') || $request->exists('inep_stage_code')) {
                    // Notas/chamada/publicação travam primeiro a turma. Obter as
                    // duas turmas em ordem de UUID antes da pessoa e matrícula.
                    $preview = (clone $enrollmentQuery)->firstOrFail();
                    $target = $request->exists('school_class_id') ? ($data['school_class_id'] ?? null) : $preview->school_class_id;
                    if ($target !== $preview->school_class_id) {
                        $this->assertClassMatches($target, $school, $preview->school_year_id);
                    }
                    SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $preview->school_year_id)
                        ->whereIn('id', array_filter([$preview->school_class_id, $target]))->orderBy('id')->lockForUpdate()->get(['id']);
                }
                $locked = Student::query()->selectRaw('students.*, xmin::text AS row_token')->lockForUpdate()->findOrFail($aluno);
                $enrollment = $enrollmentQuery->lockForUpdate()->firstOrFail();

                // As duas versões são conferidas antes de qualquer alteração.
                if ((string) $locked->row_token !== $data['versao']) {
                    throw ValidationException::withMessages([
                        'versao' => 'Este cadastro foi alterado por outra pessoa enquanto você editava. Abra a ficha de novo e repita a alteração.',
                    ]);
                }
                if (($request->exists('school_class_id') || $request->exists('inep_stage_code'))
                    && ((string) $enrollment->row_token !== $data['versao_matricula']
                        || $preview?->school_class_id !== $enrollment->school_class_id)) {
                    throw ValidationException::withMessages([
                        'versao_matricula' => 'Esta matrícula foi alterada por outra pessoa. Abra a ficha de novo antes de escolher uma turma.',
                    ]);
                }

                if ($request->exists('school_class_id')) {
                    // A turma já vinculada pode ter sido encerrada; não se apaga
                    // seu histórico ao editar apenas outro dado do aluno.
                    if (($data['school_class_id'] ?? null) !== $enrollment->school_class_id) {
                        $this->assertClassMatches($data['school_class_id'] ?? null, $school, $enrollment->school_year_id);
                    }
                }

                $studentData = [
                    'full_name' => $data['full_name'],
                    'birth_date' => $data['birth_date'] ?? null,
                    'ra' => $raSubmitted ? ($data['ra'] ?? null) : $locked->ra,
                ];
                foreach ($addressFieldsSubmitted as $field) {
                    $studentData[$field] = $data[$field] ?? null;
                }
                $locked->fill($studentData);
                $studentDirty = $locked->isDirty();

                if ($request->exists('school_class_id')) {
                    $enrollment->fill(['school_class_id' => $data['school_class_id'] ?? null]);
                }
                if ($enrollment->isDirty('school_class_id')) {
                    $this->assertOpenAllocation([$enrollment->getOriginal('school_class_id'), $enrollment->school_class_id], $enrollment->school_year_id);
                    $this->assertClassMatches($enrollment->school_class_id, $school, $enrollment->school_year_id);
                }
                if ($request->exists('inep_stage_code') || $enrollment->isDirty('school_class_id')) {
                    $submittedCode = isset($data['inep_stage_code']) ? (int) $data['inep_stage_code'] : null;
                    if ($enrollment->isDirty('school_class_id') && $enrollment->school_class_id !== null) {
                        $destination = SchoolClass::query()->findOrFail($enrollment->school_class_id);
                        if (RenewalStage::isMulti($destination) && RenewalStage::supported($destination) && $submittedCode === null) {
                            throw ValidationException::withMessages(['inep_stage_code' => 'Informe a etapa individual da turma multisseriada.']);
                        }
                    }
                    $code = $enrollment->isDirty('school_class_id') || $submittedCode !== $enrollment->inep_stage_code
                        ? $this->validatedStageCode($enrollment->school_class_id, $submittedCode, $school, $enrollment->school_year_id)
                        : $enrollment->inep_stage_code;
                    if ($code !== $enrollment->inep_stage_code) {
                        if (ClassYearClosure::query()->whereIn('school_class_id', array_filter([$enrollment->getOriginal('school_class_id'), $enrollment->school_class_id]))->orderBy('school_class_id')->lockForUpdate()->get()->whereNotNull('closed_at')->isNotEmpty()) {
                            throw ValidationException::withMessages(['inep_stage_code' => 'Reabra o ano da turma antes de alterar a etapa individual.']);
                        }
                        $enrollment->inep_stage_code = $code;
                    }
                }
                $stageDirty = $enrollment->isDirty('inep_stage_code');
                $allocationChanged = $enrollment->isDirty('school_class_id');
                $classDirty = $enrollment->isDirty();

                if ($studentDirty) {
                    $locked->save();
                }
                if ($classDirty) {
                    $enrollment->save();
                }
                if ($allocationChanged) {
                    app(AttendanceReview::class)->allocationChanged($enrollment);
                }
                if ($stageDirty) {
                    app(AuditTrail::class)->record('tenant', 'enrollment.inep_stage.changed', StudentEnrollment::class, $enrollment->id, null, $enrollment->only(['id', 'school_id', 'school_year_id', 'school_class_id']));
                }

                return $studentDirty || $classDirty;
            }, 3);
        } catch (QueryException $exception) {
            StudentIdentityConflict::rethrow($exception);
        }

        return redirect()
            ->route('school.students.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $aluno])
            ->with('status', $changed ? 'Dados do aluno atualizados.' : 'Nenhuma alteração foi feita.');
    }

    /** @return array{0: Municipality, 1: School} */
    private function authorizeSchool(Request $request, string $escola): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('manageStudents', [$school, $municipality]);

        return [$municipality, $school];
    }

    /** Páginas de formulário levam ao desafio do segundo fator e voltam depois. */
    private function requireTwoFactor(Request $request): ?RedirectResponse
    {
        if (app(TwoFactorSession::class)->isVerified($request, $request->user()->fresh())) {
            return null;
        }

        return redirect()->guest(route('two-factor.challenge'));
    }

    private function activeStudentOf(School $school): Builder
    {
        return Student::query()->selectRaw('students.*, xmin::text AS row_token')
            ->whereHas('enrollments', function (Builder $enrollments) use ($school): void {
                $enrollments->where('school_id', $school->id)->where('status', 'active');
            });
    }

    private function activeEnrollmentOf(School $school, string $studentId): Builder
    {
        return StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')
            ->where('student_id', $studentId)
            ->where('school_id', $school->id)->where('status', 'active')
            ->orderByDesc('started_at')->orderByDesc('id');
    }

    private function classesOf(School $school, ?string $yearId = null, ?string $selectedClassId = null)
    {
        return SchoolClass::query()->where('school_id', $school->id)
            ->when($yearId, fn (Builder $query) => $query->where('school_year_id', $yearId))
            ->where(function (Builder $query) use ($selectedClassId): void {
                $query->whereIn('status', ['active', 'planned']);
                if ($selectedClassId !== null) {
                    // Uma turma encerrada continua visível no histórico da matrícula.
                    $query->orWhere('id', $selectedClassId);
                }
            })
            ->with('schoolYear')->orderBy('name')->get();
    }

    private function assertClassMatches(?string $classId, School $school, string $yearId): void
    {
        if ($classId === null) {
            return;
        }

        if (! SchoolClass::query()->where('school_id', $school->id)
            ->where('school_year_id', $yearId)->whereIn('status', ['active', 'planned'])
            ->whereKey($classId)->exists()) {
            throw ValidationException::withMessages([
                'school_class_id' => 'Escolha uma turma ativa ou planejada desta escola e do mesmo ano letivo.',
            ]);
        }
    }

    /** A turma é o pai que o fechamento também trava; protege inclusive etapa nula. */
    private function assertOpenAllocation(array $classIds, string $yearId): void
    {
        $classIds = array_values(array_unique(array_filter($classIds)));
        SchoolClass::query()->whereIn('id', $classIds)->orderBy('id')->lockForUpdate()->get(['id']);
        if (SchoolYear::query()->whereKey($yearId)->where('status', 'completed')->exists()
            || ClassYearClosure::query()->whereIn('school_class_id', $classIds)->orderBy('school_class_id')->lockForUpdate()->get()->whereNotNull('closed_at')->isNotEmpty()) {
            throw ValidationException::withMessages(['school_class_id' => 'Reabra o ano da turma antes de alterar sua alocação.']);
        }
    }

    /** Campo do registro 60 do Censo; só se aplica a turma multisseriada. */
    private function validatedStageCode(?string $classId, mixed $value, School $school, string $yearId): ?int
    {
        if ($value === null) {
            return null;
        }
        $class = SchoolClass::query()->where('school_id', $school->id)->where('school_year_id', $yearId)
            ->whereKey($classId)->lockForUpdate()->first();
        $code = (int) $value;
        if ($class === null || ! RenewalStage::isMulti($class) || ! RenewalStage::supported($class)) {
            throw ValidationException::withMessages(['inep_stage_code' => 'Informe etapa individual somente em turma multisseriada.']);
        }
        if (! RenewalStage::allowsCode($class, $code)) {
            throw ValidationException::withMessages(['inep_stage_code' => 'A etapa individual não pertence às etapas atendidas pela turma.']);
        }

        return $code;
    }

    private function assertRaAvailable(?string $ra, ?string $exceptStudentId = null): void
    {
        if ($ra === null) {
            return;
        }

        $query = Student::query()->withoutGlobalScope('not_merged')->whereRaw("replace(upper(ra), '-', '') = replace(upper(?), '-', '')", [$ra]);
        if ($exceptStudentId !== null) {
            $query->where('id', '!=', $exceptStudentId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'ra' => 'Este RA já está cadastrado. Confira o registro existente antes de prosseguir.',
            ]);
        }
    }

    private function censusRules(): array
    {
        return [
            'social_name' => ['nullable', 'string', 'min:3', 'max:180', 'regex:/\A\p{L}[\p{L}\p{M}\' .-]*\z/u'],
            'sex' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::SEX_LABELS))],
            'race_color' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::RACE_LABELS))],
            'nationality' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::NATIONALITY_LABELS))],
            'birthplace_city' => ['nullable', 'string', 'max:120'],
            'birthplace_state' => ['nullable', 'string', 'size:2', BrazilianStates::VALIDATION_RULE],
            'cpf' => ['nullable', 'string', 'max:20', new Cpf],
            'rg_number' => ['nullable', 'string', 'regex:/\A[0-9]{4,14}[0-9X]?\z/'],
            'rg_issuer' => ['nullable', 'string', 'max:20', 'regex:/\A[\p{L}\/ .-]+\z/u'],
            'rg_state' => ['nullable', 'string', 'size:2', BrazilianStates::VALIDATION_RULE],
            'rg_issued_at' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'birth_certificate' => ['nullable', 'string', 'max:80', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ! IdentityDocuments::birthCertificateIsValid($value)) {
                    $fail(ctype_digit($value)
                        ? 'A matrícula da certidão tem 32 números. Confira na certidão.'
                        : 'Use só letras, números e a pontuação da certidão (exemplo: Livro A-12, folha 34, termo 5678).');
                }
            }],
        ];
    }

    /** Ajusta só os campos do Censo que vieram no formulário. */
    private function normalizeCensusInput(Request $request): void
    {
        $merge = [];
        foreach (['social_name', 'birthplace_city'] as $field) {
            if ($request->exists($field)) {
                $value = $field === 'social_name'
                    ? $this->normalizeName($request->input($field))
                    : $this->normalizeAddressPart($request->input($field));
                $merge[$field] = $value === '' ? null : $value;
            }
        }
        foreach (['sex', 'race_color', 'nationality'] as $field) {
            if ($request->exists($field)) {
                $value = $request->input($field);
                $merge[$field] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
            }
        }
        if ($request->exists('birthplace_state')) {
            $value = $request->input('birthplace_state');
            $merge['birthplace_state'] = is_string($value) ? (trim($value) === '' ? null : strtoupper(trim($value))) : $value;
        }
        if ($request->exists('cpf')) {
            $value = $request->input('cpf');
            $merge['cpf'] = is_string($value) ? (trim($value) === '' ? null : (Cpf::normalize($value) ?? trim($value))) : $value;
        }
        if ($request->exists('rg_number')) {
            $value = $request->input('rg_number');
            $merge['rg_number'] = is_string($value) && preg_match('/\A[0-9Xx.\s\/-]*\z/u', $value) === 1 ? IdentityDocuments::normalizeRg($value) : $value;
        }
        if ($request->exists('rg_issuer')) {
            $value = $request->input('rg_issuer');
            $merge['rg_issuer'] = is_string($value) ? (trim($value) === '' ? null : strtoupper(trim($value))) : $value;
        }
        foreach (['rg_state', 'rg_issued_at'] as $field) {
            if ($request->exists($field)) {
                $value = $request->input($field);
                $merge[$field] = is_string($value) ? (trim($value) === '' ? null : ($field === 'rg_state' ? strtoupper(trim($value)) : trim($value))) : $value;
            }
        }
        if ($request->exists('birth_certificate')) {
            $value = $request->input('birth_certificate');
            $normalized = is_string($value) ? IdentityDocuments::normalizeBirthCertificate($value) : $value;
            $merge['birth_certificate'] = $normalized === '' ? $value : $normalized;
        }
        $request->merge($merge);
    }

    /** O mesmo CPF não pode estar em dois cadastros ativos; a mensagem não revela de quem é. */
    private function assertCpfAvailable(?string $cpf, ?string $exceptStudentId = null): void
    {
        if ($cpf === null) {
            return;
        }

        $taken = Student::query()->withoutGlobalScope('not_merged')->where('cpf', $cpf)
            ->when($exceptStudentId !== null, fn (Builder $query) => $query->whereKeyNot($exceptStudentId))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['cpf' => 'Este CPF já está no cadastro de outro aluno da rede. Confira o documento.']);
        }
    }

    /** Normaliza os dados opcionais sem aceitar letras ou pontuação indevida no CEP. */
    private function normalizeAddressInput(Request $request): void
    {
        $request->merge([
            'address_street' => $this->normalizeAddressPart($request->input('address_street')),
            'address_number' => $this->normalizeAddressPart($request->input('address_number')),
            'address_complement' => $this->normalizeAddressPart($request->input('address_complement')),
            'address_city' => $this->normalizeAddressPart($request->input('address_city')),
            'address_state' => is_string($request->input('address_state')) ? strtoupper(trim($request->input('address_state'))) : $request->input('address_state'),
            'address_district' => $this->normalizeAddressPart($request->input('address_district')),
            'postal_code' => $this->normalizePostalCode($request->input('postal_code')),
        ]);
    }

    private function normalizeAddressPart(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = preg_replace('/\\s+/u', ' ', trim($value));

        return $value === '' ? null : $value;
    }

    private function normalizePostalCode(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return preg_match('/\\A\\d{8}\\z/', $value) === 1
            ? substr($value, 0, 5).'-'.substr($value, 5)
            : $value;
    }

    private function normalizeRa(mixed $ra): mixed
    {
        if (! is_string($ra)) {
            return $ra;
        }

        $ra = strtoupper(preg_replace('/\\s+/', '', trim($ra)));
        if (preg_match('/\\A(\\d{9,12})([\\dX]\\/[A-Z]{2})\\z/', $ra, $matches) === 1) {
            return $matches[1].'-'.$matches[2];
        }

        return $ra === '' ? null : $ra;
    }

    private function openYears()
    {
        return SchoolYear::query()->where('status', '!=', 'completed')->orderByDesc('year')->get();
    }

    /** Remove espaços sobrando; não altera maiúsculas nem acentos digitados. */
    private function normalizeName(mixed $name): mixed
    {
        return is_string($name) ? preg_replace('/\s+/u', ' ', trim($name)) : $name;
    }

    private function sameSchoolJustNow(string $name, ?string $birthDate, string $schoolId, string $yearId): bool
    {
        return StudentEnrollment::query()->where('school_id', $schoolId)->where('school_year_id', $yearId)
            ->where('created_at', '>=', now()->subMinutes(10))
            ->whereIn('student_id', Student::query()->select('id')
                ->whereRaw(DuplicateStudents::NAME_KEY." = regexp_replace(public.f_unaccent(lower(btrim(?))), '\\s+', ' ', 'g')", [$name])
                ->when($birthDate !== null, fn ($query) => $query->where(fn ($q) => $q->whereNull('birth_date')->orWhereDate('birth_date', $birthDate))))
            ->exists();
    }
}
