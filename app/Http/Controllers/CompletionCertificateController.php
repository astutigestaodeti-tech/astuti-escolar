<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Documents\CompletionCertificate;
use App\Documents\TranscriptFingerprint;
use App\Documents\VerificationCode;
use App\EducacaoEspecial\TextoPedagogico;
use App\Institution\Brasao;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Security\TwoFactorSession;
use App\Students\StudentSearch;
use App\Support\Qr\VerificationQrCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class CompletionCertificateController extends Controller
{
    // Namespace próprio, exclusivo da emissão e revogação destes documentos.
    private const LOCK = 'school_completion_certificate';

    private function scope(Request $request, string $escola): array
    {
        $municipality = $request->attributes->get('astuti.municipality');
        $school = School::query()->where('status', 'active')->findOrFail($escola);
        Gate::authorize('manageStudents', [$school, $municipality]);

        return [$municipality, $school];
    }

    private function student(School $school, string $aluno): Student
    {
        $entry = StudentEnrollment::query()->where('school_id', $school->id)->where('student_id', $aluno)->firstOrFail();

        return Student::query()->findOrFail($entry->student_id);
    }

    public function index(Request $request, string $municipio, string $escola): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $filters = $request->validate([
            'busca' => ['nullable', 'string', 'max:120'],
            'ano' => ['nullable', 'uuid'],
            'turma' => ['nullable', 'uuid'],
        ]);
        $search = trim((string) ($filters['busca'] ?? ''));
        $years = SchoolYear::query()->whereIn('id', StudentEnrollment::query()->where('school_id', $school->id)
            ->whereIn('status', ['active', 'completed'])->select('school_year_id'))->orderByDesc('year')->get();
        $year = isset($filters['ano']) ? $years->firstWhere('id', $filters['ano']) : null;
        abort_if(isset($filters['ano']) && $year === null, 404);
        $classes = $year === null ? collect() : SchoolClass::query()->where('school_id', $school->id)
            ->where('school_year_id', $year->id)->orderBy('name')->get(['id', 'name']);
        $class = isset($filters['turma']) ? $classes->firstWhere('id', $filters['turma']) : null;
        abort_if(isset($filters['turma']) && $class === null, 404);

        // Um aluno por linha (antes havia uma linha por matrícula): a matrícula
        // mostrada é a mais recente que atende aos filtros.
        $matching = function ($query) use ($school, $year, $class): void {
            $query->where('student_enrollments.school_id', $school->id)->whereIn('student_enrollments.status', ['active', 'completed'])
                ->when($year !== null, fn ($q) => $q->where('student_enrollments.school_year_id', $year->id))
                ->when($class !== null, fn ($q) => $q->where('student_enrollments.school_class_id', $class->id));
        };
        $students = Student::query()->whereNull('deleted_at')->whereHas('enrollments', $matching);
        if ($search !== '') {
            StudentSearch::apply($students, $search);
        }
        $students = $students->with(['enrollments' => fn ($query) => $query->tap($matching)
            ->join('school_years as ano_certificado', 'ano_certificado.id', '=', 'student_enrollments.school_year_id')
            ->orderByDesc('ano_certificado.year')->select('student_enrollments.*')->with(['schoolClass', 'schoolYear'])])
            ->orderBy('full_name')->orderBy('id')
            ->paginate($request->boolean('imprimir') ? 1000 : 25)->withQueryString();

        return response()->view('documents.certificates-index', compact('municipality', 'school', 'students', 'search', 'years', 'year', 'classes', 'class'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $request, string $municipio, string $escola, string $aluno): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $student = $this->student($school, $aluno);
        $entries = StudentEnrollment::query()->where('school_id', $school->id)->where('student_id', $student->id)
            ->with(['schoolClass', 'schoolYear'])->get()->filter(fn ($entry) => CompletionCertificate::eligible(
                $entry,
                StudentFinalResult::query()->where('student_enrollment_id', $entry->id)->first(),
                ClassYearClosure::query()->where('school_class_id', $entry->school_class_id)->first(),
            ) !== null);
        $documents = IssuedDocument::query()->where('school_id', $school->id)->where('student_id', $student->id)
            ->whereIn('kind', array_keys(IssuedDocument::CERTIFICATES))->latest('issued_at')->get();
        $emitidas = $documents->whereNull('revoked_at')->pluck('enrollment_id')->all();
        $entries = $entries->reject(fn ($entry) => in_array($entry->id, $emitidas, true))->values();

        return response()->view('documents.certificates-create', compact('municipality', 'school', 'student', 'entries', 'documents'))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $municipio, string $escola, string $aluno): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $student = $this->student($school, $aluno);
        $back = fn () => redirect()->route('school.students.certificates.create', [$municipio, $escola, $aluno], 303);
        $validator = Validator::make($request->only(['matricula', 'livro', 'folha', 'registro']), [
            'matricula' => ['required', 'uuid'],
            'livro' => ['nullable', 'string', 'max:40', 'regex:/\A[\pL\pN .\/-]+\z/u'],
            'folha' => ['nullable', 'string', 'max:40', 'regex:/\A[\pL\pN .\/-]+\z/u'],
            'registro' => ['nullable', 'string', 'max:40', 'regex:/\A[\pL\pN .\/-]+\z/u'],
        ]);
        if ($validator->fails()) {
            return $back()->withErrors(['certificado' => 'Confira a matrícula, o livro, a folha e o registro.']);
        }
        $data = $validator->validated();
        foreach (['livro', 'folha', 'registro'] as $field) {
            if (isset($data[$field]) && preg_match('/\A[\pN .\/-]+\z/u', $data[$field]) !== 1 && TextoPedagogico::motivo($data[$field], 40) !== null) {
                return $back()->withErrors(['certificado' => 'Use apenas referências administrativas, sem dados clínicos.']);
            }
        }

        $document = DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $student, $data) {
            DB::connection('tenant')->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]);
            $actor = $request->user()->fresh();
            Gate::forUser($actor)->authorize('manageStudents', [$school, $municipality]);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $candidate = StudentEnrollment::query()->where('school_id', $school->id)->where('student_id', $student->id)->find($data['matricula']);
            if (! $candidate) {
                return null;
            }
            $class = SchoolClass::query()->lockForUpdate()->find($candidate->school_class_id);
            if (! $class) {
                return null;
            }
            $school = School::query()->where('status', 'active')->sharedLock()->findOrFail($school->id);
            Gate::forUser($actor)->authorize('manageStudents', [$school, $municipality]);
            SchoolYear::query()->whereKey($class->school_year_id)->sharedLock()->first();
            SchoolClassCensus::query()->whereKey($class->id)->sharedLock()->first();
            $closure = ClassYearClosure::query()->whereKey($class->id)->lockForUpdate()->first();
            $student = Student::query()->lockForUpdate()->findOrFail($student->id);
            $entry = StudentEnrollment::query()->where('school_id', $school->id)->where('student_id', $student->id)->lockForUpdate()->findOrFail($candidate->id);
            if ($entry->school_class_id !== $class->id) {
                return null;
            }
            $result = StudentFinalResult::query()->where('student_enrollment_id', $entry->id)->lockForUpdate()->first();
            $kind = CompletionCertificate::eligible($entry, $result, $closure);
            if (! $kind) {
                return null;
            }
            // Um único documento válido por matrícula: nova emissão só depois de revogar o anterior.
            if (IssuedDocument::query()->where('enrollment_id', $entry->id)->where('kind', $kind)->whereNull('revoked_at')->exists()) {
                return 'duplicado';
            }

            $profile = InstitutionProfile::query()->sharedLock()->find(1) ?? new InstitutionProfile(['department_name' => 'Secretaria Municipal de Educação']);
            do {
                $code = VerificationCode::generate();
            } while (IssuedDocument::query()->where('verification_code', $code)->exists());
            $issuedAt = now();
            $crest = Brasao::base64($municipality) ?? '';
            $payload = [
                'kind' => $kind, 'student' => $student->full_name, 'year' => $entry->schoolYear->year,
                'birth_date' => $student->birth_date?->format('d/m/Y'), 'birthplace' => $student->birthplace_city,
                'birth_state' => $student->birthplace_state, 'nationality' => $student->nationality, 'ra' => $student->ra,
                'stage' => $kind === 'completion_certificate' ? 'Ensino Fundamental' : 'Educação infantil',
                'school' => $school->only(['name', 'inep_code', ...School::ADDRESS_FIELDS]),
                'institution' => $profile->only(['department_name', 'cnpj', 'phone', 'email', 'website', 'postal_code', 'address_street', 'address_number', 'address_complement', 'address_district', 'address_city', 'address_state']),
                'municipality' => $municipality->legal_name, 'crest' => $crest,
                'issued_at' => $issuedAt->copy()->timezone('America/Sao_Paulo')->format('d/m/Y H:i'),
                'issuer' => $actor->name, 'code' => $code,
                'closed_on' => $closure->closed_at->format('d/m/Y'), 'result' => $result->result,
                'book' => $data['livro'] ?? null, 'page' => $data['folha'] ?? null, 'register' => $data['registro'] ?? null,
            ];
            $document = IssuedDocument::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $school->id, 'student_id' => $student->id, 'enrollment_id' => $entry->id,
                'kind' => $kind, 'verification_code' => $code, 'issued_by' => $actor->id, 'issued_at' => $issuedAt,
                'snapshot_student_name' => $student->full_name, 'snapshot_school_name' => $school->name,
                'snapshot_municipality_name' => $municipality->legal_name, 'snapshot_school_year' => $entry->schoolYear->year,
                'snapshot_stage' => $class->stage, 'snapshot_class_name' => $class->name, 'snapshot_shift' => $class->shift,
                'declaration_snapshot' => ['payload' => $payload, 'sha256' => TranscriptFingerprint::fromSnapshot($payload)],
            ]);
            app(AuditTrail::class)->record('tenant', $kind.'.issued', IssuedDocument::class, $document->id, null, $document->only(['id', 'school_id', 'student_id', 'enrollment_id', 'issued_by', 'issued_at']));

            return $document;
        }, 3);

        if ($document === 'duplicado') {
            return $back()->withErrors(['certificado' => 'Já existe documento válido para esta matrícula. Abra o documento emitido para reimprimir ou revogue-o antes de emitir outro.']);
        }
        if (! $document) {
            return $back()->withErrors(['certificado' => 'A matrícula não possui conclusão confirmada da última etapa.']);
        }

        return redirect()->route('school.students.certificates.show', [$municipio, $escola, $aluno, $document->id], 303);
    }

    private function document(School $school, string $aluno, string $id): IssuedDocument
    {
        return IssuedDocument::query()->where('school_id', $school->id)->where('student_id', $aluno)
            ->whereIn('kind', array_keys(IssuedDocument::CERTIFICATES))->findOrFail($id);
    }

    public function show(Request $request, string $municipio, string $escola, string $aluno, string $documento): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $document = $this->document($school, $aluno, $documento);
        abort_unless(CompletionCertificate::validSnapshot($document->declaration_snapshot), 409);
        $payload = $document->declaration_snapshot['payload'];
        $perfil = new InstitutionProfile($payload['institution']);
        $escolaDocumento = new School($payload['school']);
        $qr = app(VerificationQrCode::class)->svg(route('documents.verify', ['codigo' => $document->verification_code]));
        app(AuditTrail::class)->record('tenant', $document->kind.'.viewed', IssuedDocument::class, $document->id);

        return response()->view('documents.certificate', compact('municipality', 'school', 'document', 'payload', 'perfil', 'escolaDocumento', 'qr'))->header('Cache-Control', 'private, no-store');
    }

    public function revoke(Request $request, string $municipio, string $escola, string $aluno, string $documento): RedirectResponse
    {
        [$municipality, $school] = $this->scope($request, $escola);
        $this->document($school, $aluno, $documento);
        $back = fn () => redirect()->route('school.students.certificates.create', [$municipio, $escola, $aluno], 303);
        $reason = $request->input('motivo');
        if (! is_string($reason) || mb_strlen(trim($reason)) < 10 || TextoPedagogico::motivo(trim($reason), 500) !== null) {
            return $back()->withErrors(['certificado' => 'Informe um motivo administrativo válido, com 10 a 500 caracteres, sem dados clínicos.']);
        }

        DB::connection('tenant')->transaction(function () use ($request, $municipality, $school, $aluno, $documento, $reason): void {
            DB::connection('tenant')->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK]);
            $actor = $request->user()->fresh();
            Gate::forUser($actor)->authorize('manageStudents', [$school, $municipality]);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $document = $this->document($school, $aluno, $documento);
            if ($document->revoked_at) {
                return;
            }
            $document->forceFill(['revoked_at' => now(), 'revoked_by' => $actor->id, 'revoke_reason' => trim($reason)])->save();
            app(AuditTrail::class)->record('tenant', $document->kind.'.revoked', IssuedDocument::class, $document->id, null, $document->only(['id', 'school_id', 'student_id', 'revoked_at', 'revoked_by']) + ['reason_changed' => true]);
        }, 3);

        return $back()->with('status', 'Documento revogado.');
    }

    public function blank(Request $request, string $municipio, string $escola): Response
    {
        [$municipality, $school] = $this->scope($request, $escola);

        return response()->view('students.registration-blank', compact('municipality', 'school'))->header('Cache-Control', 'private, no-store');
    }
}
