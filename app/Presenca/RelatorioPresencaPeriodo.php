<?php

namespace App\Presenca;

use App\Academics\SchoolYearReference;
use App\Attendance\SistemaPresenca;
use App\Audit\AuditTrail;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

final class RelatorioPresencaPeriodo
{
    private const PRIVADO = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'Pragma' => 'no-cache',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function __construct(
        private readonly SistemaPresenca $presenca,
        private readonly AuditTrail $auditoria,
        private readonly SocialBenefitReportSelection $socialBenefits,
    ) {}

    public function response(
        Request $request,
        Municipality $municipality,
        ?School $school = null,
    ): Response {
        $this->authorize($municipality, $school);

        $exercicio = $request->query('exercicio');
        $p = $request->query('periodo');
        $emDia = $request->query('incluir_em_dia');
        $imprimir = $request->query('imprimir');
        $beneficiarios = $request->query(
            'somente_beneficiarios'
        );

        abort_unless(
            $beneficiarios === null
                || in_array($beneficiarios, ['0', '1'], true),
            422,
            'Filtro de beneficiários inválido.',
        );

        $podeConsultarBeneficiarios = $this->socialBenefits->allowed(
            $request,
            $municipality,
            $school,
        );

        abort_if(
            $beneficiarios !== null
                && ! $podeConsultarBeneficiarios,
            403,
        );

        $somenteBeneficiarios = $beneficiarios === '1';

        abort_unless(
            $exercicio === null
            || (is_string($exercicio)
                && preg_match('/\A[0-9]{4}\z/D', $exercicio) === 1),
            422,
            'Exercício inválido.',
        );

        abort_unless(
            $p === null
            || (is_string($p)
                && in_array($p, ['1', '2', '3', '4', '5'], true)),
            422,
            'O período deve estar entre 1 e 5.',
        );

        abort_unless(
            $emDia === null || in_array($emDia, ['0', '1'], true),
            422,
            'Filtro de situação inválido.',
        );

        abort_unless(
            $imprimir === null || $imprimir === '1',
            422,
            'Formato de consulta inválido.',
        );

        $incluirEmDia = $emDia === '1';
        $versaoImpressao = $imprimir === '1';

        $anos = SchoolYear::query()
            ->orderByDesc('year')
            ->get([
                'id',
                'year',
                'status',
                'start_date',
                'end_date',
            ]);

        $referencia = SchoolYearReference::select(
            $anos,
            $exercicio === null ? null : (int) $exercicio,
            byNumber: true,
        );

        $ano = $referencia->year;

        $hoje = CarbonImmutable::today();

        $periodo = $p !== null
            ? (int) $p
            : ($ano !== null && $ano->year < $hoje->year
                ? 5
                : SistemaPresenca::periodoDe($hoje));

        $meses = SistemaPresenca::PERIODOS[$periodo];

        $escolas = $this->escolasAutorizadas($school);

        $situacoes = [
            SistemaPresenca::ABAIXO,
            SistemaPresenca::SEM_CHAMADA,
            SistemaPresenca::PENDENTE,
        ];

        if ($incluirEmDia) {
            $situacoes[] = SistemaPresenca::EM_DIA;
        }

        $linhas = collect();

        if ($ano !== null && $escolas->isNotEmpty()) {
            $apuracao = $this->presenca->para(
                $escolas->pluck('id')->all(),
                $ano,
                $periodo,
                includeBirthDate: true,
            );
            $fichasSociais = collect();

            if ($somenteBeneficiarios) {
                $studentIds = $apuracao
                    ->flatten(1)
                    ->whereIn('situacao', $situacoes)
                    ->pluck('aluno')
                    ->unique()
                    ->values();

                $fichasSociais = $this->socialBenefits->select(
                    $request,
                    $municipality,
                    $school,
                    $studentIds,
                );
            }

            foreach ($escolas as $escola) {
                foreach ($apuracao->get($escola->id, []) as $linha) {
                    if (! in_array($linha['situacao'], $situacoes, true)) {
                        continue;
                    }
                    if ($somenteBeneficiarios
                        && ! $fichasSociais->has($linha['aluno'])) {
                        continue;
                    }

                    $percentuais = [];

                    foreach ($meses as $mes) {
                        $percentuais[$mes] = [
                            'percentual' => $linha['meses'][$mes]['percentual'],
                            'pendente' => $linha['meses'][$mes]['pendente'],
                        ];
                    }

                    $linhas->push([
                        'escola' => $escola->name,
                        'turma' => $linha['turma'],
                        'nome' => $linha['nome'],
                        ...($somenteBeneficiarios ? [
                            'nis_mascarado' => $fichasSociais->get(
                                $linha['aluno']
                            ),
                        ] : []),
                        'nascimento' => $linha['nascimento'],
                        'meses' => $percentuais,
                        'situacao' => $linha['situacao'],
                        'lancado' => $linha['lancado'] !== null,
                        'revisar' => $linha['revisar'],
                    ]);
                }
            }
        }

        $contagem = $linhas->countBy('situacao');

        $totais = [];

        foreach ($situacoes as $situacao) {
            $totais[$situacao] = $contagem->get($situacao, 0);
        }

        $total = $linhas->count();

        $tituloEscopo = $school?->name ?? 'Rede municipal';

        $emissao = now('America/Sao_Paulo')->format('d/m/Y H:i');

        $rota = $school === null
            ? 'presence.report'
            : 'school.presence.report';

        $rotaOrigem = $school === null
            ? 'presence.network'
            : 'school.presence.index';

        $parametrosRota = [
            'municipio' => $municipality->slug,
        ];

        if ($school !== null) {
            $parametrosRota['escola'] = $school->id;
        }

        $parametros = [
            ...$parametrosRota,
            'exercicio' => $ano?->year,
            'periodo' => $periodo,
            'incluir_em_dia' => $incluirEmDia ? '1' : '0',
            ...($somenteBeneficiarios ? [
                'somente_beneficiarios' => '1',
            ] : []),
        ];

        $urlConsulta = route($rota, $parametrosRota);

        $urlRelatorio = route($rota, $parametros);

        $urlImpressao = route($rota, [
            ...$parametros,
            'imprimir' => '1',
        ]);

        $urlOrigem = route($rotaOrigem, [
            ...$parametrosRota,
            'ano' => $ano?->id,
            'periodo' => $periodo,
        ]);

        // Reconfere a autorização antes de registrar e entregar
        // qualquer conteúdo nominal.
        $this->authorize($municipality, $school);

        if ($somenteBeneficiarios) {
            abort_unless(
                $this->socialBenefits->allowed(
                    $request,
                    $municipality,
                    $school,
                ),
                403,
            );
        }
        $this->auditoria->record(
            'tenant',
            $versaoImpressao
                ? 'presenca.relatorio.print_requested'
                : 'presenca.relatorio.viewed',
            'presenca_lista',
            $school?->id,
            null,
            [
                'school_id' => $school?->id,
                'exercicio' => $ano?->year,
                'periodo' => $periodo,
                'quantidade_linhas' => $total,
                ...($somenteBeneficiarios ? [
                    'somente_beneficiarios' => true,
                ] : []),
            ],
            userId: (string) $request->user()->getAuthIdentifier(),
        );

        return response()->view(
            $versaoImpressao
                ? 'presence.report-print'
                : 'presence.report',
            compact(
                'municipality',
                'school',
                'anos',
                'ano',
                'referencia',
                'periodo',
                'meses',
                'incluirEmDia',
                'podeConsultarBeneficiarios',
                'somenteBeneficiarios',
                'linhas',
                'totais',
                'total',
                'tituloEscopo',
                'emissao',
                'urlConsulta',
                'urlRelatorio',
                'urlImpressao',
                'urlOrigem',
            ),
            200,
            self::PRIVADO,
        );
    }

    private function authorize(
        Municipality $municipality,
        ?School $school,
    ): void {
        if ($school === null) {
            Gate::authorize('viewNetworkPanel', [
                School::class,
                $municipality,
            ]);

            return;
        }

        abort_unless($school->status === 'active', 404);

        Gate::authorize('manageStudents', [
            $school,
            $municipality,
        ]);
    }

    private function escolasAutorizadas(?School $school): Collection
    {
        if ($school !== null) {
            return collect([$school]);
        }

        return School::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name']);
    }
}
