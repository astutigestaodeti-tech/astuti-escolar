<?php

namespace App\Http\Controllers;

use App\EducacaoEspecial\PlanoPedagogicoService;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PlanoPedagogicoController extends Controller
{
    private const TYPES = ['estudo-de-caso' => 1, 'pei' => 2];

    private const TITLES = ['estudo-de-caso' => 'Estudo de caso pedagógico', 'pei' => 'Plano educacional individualizado (PEI)'];

    private const TEXTS = [
        'barriers' => 'Barreiras funcionais',
        'accessibility_resources' => 'Recursos de acessibilidade',
        'objectives' => 'Objetivos pedagógicos',
        'strategies' => 'Estratégias pedagógicas',
    ];

    private const PARTICIPANTS = [
        'aee_teacher_participated' => 'Professor AEE',
        'regular_teacher_participated' => 'Professor regente',
        'coordination_participated' => 'Coordenação',
        'family_informed' => 'Família ciente',
    ];

    private const REASONS = [
        'periodicidade_invalida' => 'Informe uma periodicidade de revisão de 1 a 365 dias.',
        'rascunho_exigido' => 'Somente o rascunho atual pode ser tornado vigente.',
        'participacao_pedagogica_nao_registrada' => 'Registre a participação da coordenação e de pelo menos um professor antes de tornar vigente.',
        'cadeia_ja_encerrada' => 'O planejamento já está encerrado.',
        'fim_fora_da_vigencia' => 'Informe um encerramento compatível com a vigência do planejamento, do vínculo e do ano letivo.',
        'escopo_alterado_refaca_consulta' => 'O vínculo mudou. Confira a ficha do aluno e refaça a consulta.',
        'vinculo_inativo_ou_encerrado' => 'O vínculo está inativo ou encerrado. Não é possível criar ou tornar vigente um plano.',
        'ano_letivo_indisponivel' => 'O ano letivo não está disponível para esta operação.',
        'inicio_retroativo_nao_permitido' => 'Não é permitido iniciar uma nova versão em data anterior à de hoje. Salve um rascunho com início hoje ou futuro, dentro da matrícula e do ano letivo.',
        'inicio_ou_revisao_fora_da_vigencia' => 'O início e a revisão prevista devem respeitar a vigência do vínculo, do ano letivo e da versão anterior.',
        'versao_desatualizada_refaca_consulta' => 'Há uma versão mais recente. Confira o planejamento atual antes de tentar novamente.',
        'limite_revisoes_plano' => 'O limite de revisões do planejamento foi atingido.',
        'campos_pedagogicos_invalidos' => 'Preencha somente os campos pedagógicos e de participação previstos no formulário.',
        'texto_pedagogico_invalido' => 'Use textos pedagógicos de 3 a 500 caracteres, sem quebras de linha ou espaços nas extremidades.',
        'conteudo_clinico_nao_permitido' => 'Não registre CID, diagnóstico, laudo, medicação ou texto clínico. Descreva somente aspectos pedagógicos e funcionais.',
        'participacao_invalida' => 'Informe a participação por função, sem nomes ou contatos.',
        'data_invalida' => 'Informe uma data válida.',
        'tipo_plano_invalido' => 'Selecione estudo de caso ou PEI.',
    ];

    public function show(Request $request, string $municipio, string $escola, string $aluno, string $matricula, string $tipo): Response|RedirectResponse
    {
        return $this->read($request, $escola, $aluno, $matricula, $tipo, false);
    }

    public function print(Request $request, string $municipio, string $escola, string $aluno, string $matricula, string $tipo): Response|RedirectResponse
    {
        return $this->read($request, $escola, $aluno, $matricula, $tipo, true);
    }

    public function draft(Request $request, string $municipio, string $escola, string $aluno, string $matricula, string $tipo): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, $tipo, function (PlanoPedagogicoService $service, int $kind) use ($request, $matricula): string {
            $rules = [
                'anterior' => ['nullable', 'uuid'],
                'inicio' => ['required', 'date_format:Y-m-d'],
                'periodicidade' => ['required', 'integer', 'between:1,365'],
            ];
            foreach (array_keys(self::TEXTS) as $field) {
                $rules[$field] = ['required', 'string', 'min:3', 'max:500'];
            }
            foreach (array_keys(self::PARTICIPANTS) as $field) {
                $rules[$field] = ['required', 'boolean'];
            }
            $data = $this->validateForm($request, $rules);
            $content = array_intersect_key($data, self::TEXTS + self::PARTICIPANTS);
            foreach (array_keys(self::PARTICIPANTS) as $field) {
                $content[$field] = (bool) $content[$field];
            }
            $service->salvarRascunho($request, $matricula, $kind, $data['anterior'] ?? null, $data['inicio'], (int) $data['periodicidade'], $content);

            return 'Rascunho salvo como versão imutável.';
        });
    }

    public function activate(Request $request, string $municipio, string $escola, string $aluno, string $matricula, string $tipo): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, $tipo, function (PlanoPedagogicoService $service, int $kind) use ($request, $matricula): string {
            $data = $this->validateForm($request, ['anterior' => ['required', 'uuid'], 'confirmacao' => ['accepted']]);
            $service->tornarVigente($request, $matricula, $kind, $data['anterior']);

            return 'Nova versão publicada. A vigência começa na data prevista.';
        });
    }

    public function close(Request $request, string $municipio, string $escola, string $aluno, string $matricula, string $tipo): RedirectResponse
    {
        return $this->write($request, $escola, $aluno, $matricula, $tipo, function (PlanoPedagogicoService $service, int $kind) use ($request, $matricula): string {
            $data = $this->validateForm($request, [
                'anterior' => ['required', 'uuid'], 'fim' => ['required', 'date_format:Y-m-d'], 'confirmacao' => ['accepted'],
            ]);
            $service->encerrar($request, $matricula, $kind, $data['anterior'], $data['fim']);

            return 'Encerramento registrado em nova versão.';
        });
    }

    private function read(Request $request, string $escola, string $aluno, string $matricula, string $tipo, bool $print): Response|RedirectResponse
    {
        $this->identity($request, $escola);
        abort_unless(isset(self::TYPES[$tipo]) && $request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }

        return $this->scoped($request, $escola, $aluno, $matricula, function (Connection $db, Municipality $municipality, School $school, object $entry) use ($request, $tipo, $print): Response {
            $plan = app(PlanoPedagogicoService::class)->consultar($request, $entry->id, self::TYPES[$tipo]);
            // Não enviar nem mesmo a cabeça do rascunho à view de impressão.
            if ($print && $plan['vigente'] === null && $plan['agendada'] === null) {
                return response('Não há versão publicada para impressão.', 404);
            }
            $student = $db->table('students')->where('id', $entry->student_id)->whereNull('deleted_at')->first(['id', 'full_name']);
            abort_if($student === null, 404);
            $year = $db->table('school_years')->where('id', $entry->school_year_id)->first(['year', 'status', 'start_date', 'end_date', 'deleted_at']);
            abort_if($year === null, 404);
            $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $entry->id, 'tipo' => $tipo];
            $data = [
                'municipality' => $municipality, 'school' => $school, 'student' => $student, 'year' => (int) $year->year,
                'params' => $params, 'title' => self::TITLES[$tipo], 'texts' => self::TEXTS, 'participants' => self::PARTICIPANTS,
                'vigente' => $plan['vigente'],
            ];
            if ($print) {
                return response()->view('educacao-especial.plano-print', $data + [
                    'versaoImpressa' => $plan['vigente'] ?? $plan['agendada'],
                    'impressaoAgendada' => $plan['vigente'] === null,
                ]);
            }
            $today = today('America/Sao_Paulo')->toDateString();
            $canDraft = $entry->status === 'active' && $entry->ended_at === null && $entry->started_at !== null
                && $year->status !== 'completed' && $year->deleted_at === null && $year->end_date !== null
                && $year->end_date > $today
                && ! $db->table('enrollment_transfer_links')->where('source_enrollment_id', $entry->id)->exists();

            return response()->view('educacao-especial.plano', [
                ...$data, 'cabeca' => $plan['cabeca'], 'agendada' => $plan['agendada'], 'canDraft' => $canDraft, 'today' => $today,
                'startDate' => max($today, $entry->started_at ?? $today, $year->start_date ?? $today),
                'closeDate' => min($today, $entry->ended_at ?? $today, $year->end_date ?? $today),
            ]);
        });
    }

    private function write(Request $request, string $escola, string $aluno, string $matricula, string $tipo, callable $operation): RedirectResponse
    {
        $this->identity($request, $escola);
        abort_unless(isset(self::TYPES[$tipo]) && $request->query() === [], 422);
        if (($challenge = $this->challenge($request)) !== null) {
            return $challenge;
        }
        $params = array_intersect_key($request->route()->parameters(), array_flip(['municipio', 'escola', 'aluno', 'matricula', 'tipo']));
        $destination = fn (): RedirectResponse => redirect()->route('school.students.plans.show', $params, 303);
        $request->session()->forget(['_old_input', 'astuti.two_factor.pending_input']);
        try {
            $status = $this->scoped($request, $escola, $aluno, $matricula,
                fn (): string => $operation(app(PlanoPedagogicoService::class), self::TYPES[$tipo]));
        } catch (ValidationException $e) {
            $reason = $e->errors()['plano_pedagogico'][0] ?? '';

            return $destination()->withErrors(['plano_pedagogico' => self::REASONS[$reason] ?? 'Confira os campos obrigatórios, as datas e a confirmação da operação. Nenhuma versão foi gravada.']);
        }

        return $destination()->with('status', $status);
    }

    private function validateForm(Request $request, array $rules): array
    {
        $input = $request->except('_token');
        if (array_diff(array_keys($input), array_keys($rules)) !== []) {
            throw ValidationException::withMessages(['plano_pedagogico' => 'campos_pedagogicos_invalidos']);
        }
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            throw ValidationException::withMessages(['plano_pedagogico' => 'formulario_invalido']);
        }

        return $validator->validated();
    }

    private function identity(Request $request, string $schoolId): array
    {
        $context = app(TenantContext::class)->current();
        $municipality = $context?->fresh();
        $actor = $request->user()?->fresh();
        abort_unless($municipality instanceof Municipality && $municipality->status === 'active'
            && $municipality->db_key === $context->db_key
            && $request->attributes->get('astuti.municipality')?->id === $municipality->id
            && $actor instanceof User, 403);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId, ['id', 'name', 'status', 'inep_code']);
        Gate::forUser($actor)->authorize('manageHealth', [$school, $municipality]);

        return [$municipality, $school, $actor];
    }

    private function challenge(Request $request): ?RedirectResponse
    {
        $actor = $request->user()?->fresh();
        $factor = app(TwoFactorSession::class);
        if ($actor instanceof User && $factor->isRecentlyVerifiedWithoutBypass($request, $actor)) {
            return null;
        }
        $factor->rememberDestination($request, 'Confirme o segundo fator novamente. O conteúdo digitado não será guardado nem reenviado.');

        return redirect()->route('two-factor.challenge');
    }

    private function scoped(Request $request, string $escola, string $aluno, string $matricula, callable $operation): mixed
    {
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $request, $escola, $aluno, $matricula, $operation): mixed {
            // O serviço adquire a mesma trava reentrante e os pais na
            // ordem aprovada. A transação externa mantém essas travas
            // até a conferência final do escopo da URL.
            $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [PlanoPedagogicoService::LOCK_KEY]);
            [$municipality, $school, $actor] = $this->identity($request, $escola);
            abort_unless(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor), 403);
            $scope = fn () => $db->table('student_enrollments')->where('id', $matricula)->where('school_id', $school->id)
                ->where('student_id', $aluno)->whereNull('deleted_at')->first(['id', 'student_id', 'school_id', 'school_year_id', 'status', 'started_at', 'ended_at']);
            $entry = $scope();
            abort_if($entry === null || ! $db->table('students')->where('id', $aluno)->whereNull('deleted_at')->exists(), 404);
            $result = $operation($db, $municipality, $school, $entry);
            $current = $scope();
            [$freshMunicipality, , $freshActor] = $this->identity($request, $escola);
            abort_unless($current !== null && $current->school_year_id === $entry->school_year_id
                && $freshMunicipality->id === $municipality->id && $freshMunicipality->db_key === $municipality->db_key
                && $freshActor->id === $actor->id && app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $freshActor), 403);

            return $result;
        }, 3);
    }
}
