<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentSocialBenefit;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Students\Nis;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class StudentSocialBenefitController extends Controller
{
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Pragma' => 'no-cache',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function edit(
        Request $request,
        string $municipio,
        string $escola,
        string $aluno,
    ): Response {
        [$municipality, $school, $student] = $this->authorizedStudent(
            $request,
            $escola,
            $aluno,
        );

        $reveal = $request->query('revelar');

        abort_unless(
            $reveal === null || $reveal === '1',
            422,
            'Formato de consulta inválido.',
        );

        $profile = StudentSocialBenefit::query()->find($student->id);

        $maskedNis = $profile?->maskedNis();

        $fullNis = $reveal === '1' ? $profile?->nis : null;

        $beneficiary = $profile?->beneficiaryLabel()
            ?? 'Não informado';

        $revision = $profile?->revision ?? 0;

        $updatedAt = $profile?->updated_at
            ?->setTimezone('America/Sao_Paulo')
            ->format('d/m/Y H:i');

        $updatedBy = $profile === null
            ? null
            : User::query()
                ->whereKey($profile->updated_by)
                ->value('name');

        $this->authorizedStudent($request, $escola, $aluno);

        app(AuditTrail::class)->record(
            'tenant',
            $fullNis !== null
                ? 'social_benefit.nis_revealed'
                : 'social_benefit.viewed',
            StudentSocialBenefit::class,
            $student->id,
            null,
            [
                'student_id' => $student->id,
                'school_id' => $school->id,
                'nis_present' => $maskedNis !== null,
                'revision' => $revision,
            ],
        );

        return response()->view(
            'students.social-benefits.edit',
            compact(
                'municipality',
                'school',
                'student',
                'maskedNis',
                'fullNis',
                'beneficiary',
                'revision',
                'updatedAt',
                'updatedBy',
            ),
            200,
            self::PRIVATE_HEADERS,
        );
    }

    public function update(
        Request $request,
        string $municipio,
        string $escola,
        string $aluno,
    ): RedirectResponse {
        [$municipality, $school, $student] = $this->authorizedStudent(
            $request,
            $escola,
            $aluno,
        );

        abort_if($request->isJson(), 415);

        $parameters = [
            'municipio' => $municipality->slug,
            'escola' => $school->id,
            'aluno' => $student->id,
        ];

        $back = fn (): RedirectResponse => redirect()->route(
            'school.students.social-benefits.edit',
            $parameters,
            303,
        );

        // Ler exclusivamente o corpo do formulário, nunca a query.
        $validator = Validator::make(
            $request->request->all(),
            [
                'nis' => [
                    'nullable',
                    'string',
                    'size:11',
                    function (
                        string $attribute,
                        mixed $value,
                        \Closure $fail,
                    ): void {
                        if (! Nis::valid($value)) {
                            $fail('Informe um NIS com dígito verificador válido.');
                        }
                    },
                ],
                'remove_nis' => [
                    'nullable',
                    Rule::in(['1']),
                ],
                'beneficiary' => [
                    'nullable',
                    Rule::in(['yes', 'no', 'unknown']),
                ],
                'revision' => [
                    'required',
                    'integer',
                    'min:0',
                    'max:2147483646',
                ],
            ],
        );

        // Nunca usar withInput(), old() ou lançar uma ValidationException
        // que possa guardar o identificador recusado na sessão.
        if ($validator->fails()) {
            return $back()->withErrors([
                'social_benefit' => 'Confira o NIS e os demais campos do cadastro social.',
            ]);
        }

        $data = $validator->validated();

        if (($data['remove_nis'] ?? null) === '1'
            && ($data['nis'] ?? null) !== null) {
            return $back()->withErrors([
                'social_benefit' => 'Escolha entre substituir ou remover o NIS.',
            ]);
        }

        $result = DB::connection('tenant')->transaction(
            function () use (
                $request,
                $escola,
                $aluno,
                $data,
            ): string {
                [, $school, $student] = $this->authorizedStudent(
                    $request,
                    $escola,
                    $aluno,
                    lock: true,
                );

                // A identidade do aluno é bloqueada antes da ficha,
                // inclusive na primeira inclusão.
                $profile = StudentSocialBenefit::query()
                    ->lockForUpdate()
                    ->find($student->id);

                $revision = $profile?->revision ?? 0;

                if ($revision !== (int) $data['revision']) {
                    return 'conflict';
                }

                $previousNis = $profile?->nis;
                $previousBeneficiary = $profile?->beneficiary;

                $nis = ($data['remove_nis'] ?? null) === '1'
                    ? null
                    : ($data['nis'] ?? $previousNis);

                $beneficiary = match ($data['beneficiary'] ?? null) {
                    'yes' => true,
                    'no' => false,
                    'unknown' => null,
                    default => $previousBeneficiary,
                };

                $nisChanged = $previousNis !== $nis;

                $beneficiaryChanged =
                    $previousBeneficiary !== $beneficiary;

                if (! $nisChanged && ! $beneficiaryChanged) {
                    return 'unchanged';
                }

                $profile ??= new StudentSocialBenefit([
                    'student_id' => $student->id,
                ]);

                $profile->fill([
                    'beneficiary' => $beneficiary,
                    'revision' => $revision + 1,
                    'updated_by' => $request->user()->id,
                    'updated_at' => now(),
                ]);

                if ($nisChanged) {
                    $profile->nis = $nis;
                }

                $this->authorizedStudent(
                    $request,
                    $escola,
                    $aluno,
                );

                $profile->save();

                app(AuditTrail::class)->record(
                    'tenant',
                    $revision === 0
                        ? 'social_benefit.created'
                        : 'social_benefit.updated',
                    StudentSocialBenefit::class,
                    $student->id,
                    null,
                    [
                        'student_id' => $student->id,
                        'school_id' => $school->id,
                        'nis_present' => $nis !== null,
                        'nis_changed' => $nisChanged,
                        'beneficiary_changed' => $beneficiaryChanged,
                        'revision' => $profile->revision,
                    ],
                );

                return 'saved';
            },
            3,
        );

        if ($result === 'conflict') {
            return $back()->withErrors([
                'social_benefit' => 'O cadastro foi atualizado por outra pessoa. Confira novamente antes de salvar.',
            ]);
        }

        return $back()->with(
            'status',
            $result === 'unchanged'
                ? 'Nenhuma alteração necessária.'
                : 'Cadastro social atualizado.',
        );
    }

    private function authorizedStudent(
        Request $request,
        string $escola,
        string $aluno,
        bool $lock = false,
    ): array {
        $municipality = $request->attributes->get(
            'astuti.municipality',
        );

        $school = School::query()
            ->where('status', 'active')
            ->findOrFail($escola);

        $actor = $request->user()?->fresh();

        abort_if($actor === null, 403);

        Gate::forUser($actor)->authorize(
            'manageSocialBenefits',
            [$school, $municipality],
        );

        abort_unless(
            app(TwoFactorSession::class)
                ->isRecentlyVerifiedWithoutBypass($request, $actor),
            403,
        );

        $query = Student::query()
            ->whereHas(
                'enrollments',
                fn ($query) => $query
                    ->where('school_id', $school->id)
                    ->where('status', 'active'),
            );

        if ($lock) {
            $query->lockForUpdate();
        }

        $student = $query->find($aluno);

        abort_if($student === null, 403);

        if ($lock) {
            $enrollment = StudentEnrollment::query()
                ->where('student_id', $student->id)
                ->where('school_id', $school->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->first(['id']);

            abort_if($enrollment === null, 403);
        }

        return [$municipality, $school, $student];
    }
}
