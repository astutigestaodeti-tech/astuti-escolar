`app/Presenca/RelatorioPresencaPeriodo.php`

```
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

            foreach ($escolas as $escola) {
                foreach ($apuracao->get($escola->id, []) as $linha) {
                    if (! in_array($linha['situacao'], $situacoes, true)) {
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
```

`resources/views/presence/report.blade.php`

```
@extends('layouts.municipal')

@section('title', 'Relatório por período do Sistema Presença')
@section('body-class', 'pagina-relatorio-presenca')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/presenca-relatorio-periodo.css') }}?v={{ filemtime(public_path('css/presenca-relatorio-periodo.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $urlOrigem }}">Sistema Presença</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Relatório por período</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $tituloEscopo }}</span>
            <h1>Relatório por período do Sistema Presença</h1>
            <p>Acompanhamento da frequência escolar para reunião intersetorial da Educação com a Assistência Social e o CRAS.</p>
        </div>

        <a class="botao secundario" href="{{ $urlOrigem }}">
            Voltar ao Sistema Presença
        </a>
    </div>

    <div class="nota" role="note">
        <x-icon name="info" :size="18" />

        <div>
            <p><strong>Uso restrito - reunião intersetorial Educação e Assistência Social</strong></p>

            <p>Este relatório apresenta alunos na faixa etária acompanhada pelo Sistema Presença. A inclusão de um aluno nesta relação não indica que ele seja beneficiário do Bolsa Família.</p>

            <p>A frequência apresentada corresponde à apuração local e deve ser conferida no Sistema Presença federal.</p>

            <p>A consulta nominal e a abertura da versão para impressão são auditadas.</p>
        </div>
    </div>

    <section class="folha" aria-labelledby="presenca-relatorio-filtros">
        <div class="folha-cabecalho">
            <div>
                <h2 id="presenca-relatorio-filtros">Exercício e período</h2>
                <p>Selecione o período que será analisado na reunião.</p>
            </div>
        </div>

        <div class="folha-corpo">
            <form method="GET"
                  action="{{ $urlConsulta }}"
                  class="relatorio-presenca-filtros">

                <div class="relatorio-presenca-campo">
                    <label for="exercicio">Exercício</label>

                    <select id="exercicio" name="exercicio">
                        <option value="">Ano de referência</option>

                        @foreach ($anos as $candidato)
                            <option value="{{ $candidato->year }}"
                                @selected($ano?->year === $candidato->year)>
                                {{ $candidato->year }}
                                · {{ \App\Academics\SchoolYearReference::forYear($candidato)->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="relatorio-presenca-campo">
                    <label for="periodo">Período</label>

                    <select id="periodo" name="periodo">
                        @foreach (\App\Attendance\SistemaPresenca::PERIODOS as $numero => $intervalo)
                            <option value="{{ $numero }}" @selected($periodo === $numero)>
                                {{ \App\Attendance\SistemaPresenca::rotulo($numero) }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="relatorio-presenca-campo">
                    <label for="incluir_em_dia">Situações</label>

                    <select id="incluir_em_dia" name="incluir_em_dia">
                        <option value="0" @selected(! $incluirEmDia)>
                            Somente situações de atenção
                        </option>

                        <option value="1" @selected($incluirEmDia)>
                            Todas, inclusive em dia
                        </option>
                    </select>
                </div>

                <button class="botao" type="submit">
                    Consultar
                </button>
            </form>
        </div>
    </section>

    <section class="folha relatorio-presenca-nominal"
             aria-labelledby="presenca-relatorio-resultado">

        <div class="folha-cabecalho">
            <div>
                <h2 id="presenca-relatorio-resultado">
                    {{ \App\Attendance\SistemaPresenca::rotulo($periodo) }}
                </h2>

                <p>
                    {{ $ano?->year ?? 'Sem ano letivo' }}
                    · {{ $referencia->label() }}
                    · {{ $tituloEscopo }}
                </p>
            </div>
        </div>

        <div class="folha-corpo relatorio-presenca-acoes">
            <p><strong>{{ $total }} registro(s) na seleção.</strong></p>

            @if ($ano !== null)
                <a class="botao secundario" href="{{ $urlImpressao }}">
                    <x-icon name="impressora" :size="18" />
                    Abrir versão para impressão
                </a>
            @endif
        </div>

        @include('presence.report-data')
    </section>

    <p class="relatorio-presenca-aviso-impressao">
        Para imprimir a relação nominal, utilize a versão para impressão disponibilizada pelo sistema.
    </p>
@endsection
```

`resources/views/presence/report-data.blade.php`

```
@php
    use App\Attendance\SistemaPresenca;

    $rotulos = [
        SistemaPresenca::ABAIXO => 'Abaixo do mínimo',
        SistemaPresenca::SEM_CHAMADA => 'Sem chamada',
        SistemaPresenca::PENDENTE => 'Pendente de conferência',
        SistemaPresenca::EM_DIA => 'Em dia',
    ];
@endphp

@if ($ano === null)
    <div class="folha-corpo">
        <p>Não há ano letivo disponível para esta consulta.</p>
    </div>
@elseif ($linhas->isEmpty())
    <div class="folha-corpo">
        <p>Nenhum aluno encontrado nas situações selecionadas.</p>
    </div>
@else
    <div class="rolagem relatorio-presenca-rolagem">
        <table class="tabela relatorio-presenca-tabela">
            <colgroup>
                <col class="relatorio-col-escola">
                <col class="relatorio-col-turma">
                <col class="relatorio-col-aluno">
                <col class="relatorio-col-nascimento">

                @foreach ($meses as $mes)
                    <col class="relatorio-col-percentual">
                @endforeach

                <col class="relatorio-col-situacao">
                <col class="relatorio-col-lancamento">
            </colgroup>

            <thead>
                <tr>
                    <th scope="col">Escola</th>
                    <th scope="col">Turma</th>
                    <th scope="col">Aluno</th>
                    <th scope="col">Nascimento</th>

                    @foreach ($meses as $mes)
                        <th scope="col">
                            {{ ucfirst(SistemaPresenca::NOMES_DOS_MESES[$mes]) }}
                        </th>
                    @endforeach

                    <th scope="col">Situação</th>
                    <th scope="col">Lançamento no Presença</th>
                </tr>
            </thead>

            <tbody>
                @foreach ($linhas as $linha)
                    <tr>
                        <td>{{ $linha['escola'] }}</td>
                        <td>{{ $linha['turma'] }}</td>

                        <th scope="row">
                            {{ $linha['nome'] }}
                        </th>

                        <td>{{ $linha['nascimento'] }}</td>

                        @foreach ($meses as $mes)
                            @php
                                $dados = $linha['meses'][$mes];
                            @endphp

                            <td class="relatorio-presenca-percentual">
                                @if ($dados['pendente'])
                                    A conferir
                                @elseif ($dados['percentual'] === null)
                                    Sem registro
                                @else
                                    {{ $dados['percentual'] }}%
                                @endif
                            </td>
                        @endforeach

                        <td>
                            {{ $rotulos[$linha['situacao']] }}
                        </td>

                        <td>
                            @if (! $linha['lancado'])
                                Não marcado
                            @elseif ($linha['revisar'])
                                Marcado - revisar lançamento
                            @else
                                Marcado
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<div class="folha-corpo relatorio-presenca-totais">
    <h2>Totais por situação</h2>

    <dl class="relatorio-presenca-resumo">
        @foreach ($totais as $situacao => $quantidade)
            <div>
                <dt>{{ $rotulos[$situacao] }}</dt>
                <dd>{{ $quantidade }}</dd>
            </div>
        @endforeach

        <div class="relatorio-presenca-total-geral">
            <dt>Total de registros</dt>
            <dd>{{ $total }}</dd>
        </div>
    </dl>

    <div class="relatorio-presenca-observacoes">
        <p>Os totais correspondem aos registros por escola e aluno. Em caso de transferência no período, o mesmo aluno pode aparecer em mais de uma escola.</p>

        <p>O lançamento marcado é um controle manual local e não constitui recibo ou confirmação do MEC.</p>

        <p>O percentual considera as marcas de frequência apuradas pelo Sistema Presença local. Ausência de registro ou pendência de vínculo não equivale a frequência de 0%.</p>
    </div>
</div>
```

`resources/views/presence/report-print.blade.php`

```
@extends('layouts.documento')

@section('title', 'Relatório por período do Sistema Presença')
@section('documento-classe', 'documento-relatorio-presenca')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/presenca-relatorio-periodo.css') }}?v={{ filemtime(public_path('css/presenca-relatorio-periodo.css')) }}">
@endpush

@php
    $voltarDocumento = $urlRelatorio;
    $orientacaoDocumento = 'portrait';
    $escolaDocumento = $school;
    $dataEmissaoDocumento = $emissao;

    $identificacaoDocumento = [
        'Abrangência' => $tituloEscopo,
        'Exercício' => $ano?->year ?? 'Sem ano letivo',
        'Período' => \App\Attendance\SistemaPresenca::rotulo($periodo),
        'Seleção' => $incluirEmDia
            ? 'Todas as situações'
            : 'Somente situações de atenção',
    ];
@endphp

@section('content')
    <div class="relatorio-presenca-finalidade">
        <p>Relação nominal de acompanhamento da frequência escolar para reunião intersetorial da Educação com a Assistência Social e o CRAS.</p>

        <p>A inclusão nesta relação não identifica o aluno como beneficiário do Bolsa Família. Os dados representam a apuração escolar local.</p>
    </div>

    @include('presence.report-data')
@endsection

@section('documento-rodape')
    <footer class="doc-rodape relatorio-presenca-rodape">
        <p>
            <strong>Uso restrito - reunião intersetorial Educação e Assistência Social</strong>
        </p>

        <p>Documento de trabalho institucional. Preserve a confidencialidade dos dados dos alunos.</p>
    </footer>
@endsection
```

`public/css/presenca-relatorio-periodo.css`

```
.relatorio-presenca-filtros {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 14px;
}

.relatorio-presenca-campo {
    display: flex;
    flex: 1 1 190px;
    flex-direction: column;
    gap: 8px;
    min-width: 0;
}

.relatorio-presenca-campo label {
    font-weight: 600;
}

.relatorio-presenca-campo select {
    box-sizing: border-box;
    width: 100%;
    max-width: 100%;
    min-width: 0;
}

.relatorio-presenca-acoes {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}

.relatorio-presenca-acoes p {
    margin: 0;
}

.relatorio-presenca-rolagem {
    max-width: 100%;
    overflow-x: auto;
}

.relatorio-presenca-tabela {
    width: 100%;
    border-collapse: collapse;
}

.relatorio-presenca-tabela td,
.relatorio-presenca-tabela th {
    vertical-align: top;
    overflow-wrap: anywhere;
}

.relatorio-presenca-tabela tbody th {
    text-align: left;
    font-weight: 600;
}

.relatorio-presenca-percentual {
    text-align: center;
}

.relatorio-presenca-resumo {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
    gap: 12px;
    margin: 16px 0;
}

.relatorio-presenca-resumo > div {
    padding: 12px;
    border: 1px solid var(--borda, #d1d5db);
    border-radius: 6px;
}

.relatorio-presenca-resumo dt {
    font-size: 0.875rem;
    line-height: 1.4;
}

.relatorio-presenca-resumo dd {
    margin: 6px 0 0;
    font-size: 1.35rem;
    font-weight: 700;
}

.relatorio-presenca-total-geral {
    font-weight: 700;
}

.relatorio-presenca-observacoes {
    font-size: 0.875rem;
    line-height: 1.5;
}

.relatorio-presenca-observacoes p {
    margin: 8px 0;
}

.relatorio-presenca-finalidade {
    margin-bottom: 12px;
    line-height: 1.45;
}

.relatorio-presenca-finalidade p {
    margin: 0 0 8px;
}

.relatorio-presenca-rodape {
    margin-top: 16px;
    padding-top: 8px;
    border-top: 1px solid #888;
    text-align: center;
    font-size: 11px;
}

.relatorio-presenca-rodape p {
    margin: 4px 0;
}

.relatorio-presenca-aviso-impressao {
    display: none;
}

@media screen and (max-width: 640px) {
    .relatorio-presenca-filtros {
        align-items: stretch;
    }

    .relatorio-presenca-campo {
        flex-basis: 100%;
    }

    .relatorio-presenca-filtros > .botao {
        width: 100%;
    }

    .relatorio-presenca-acoes {
        align-items: flex-start;
        flex-direction: column;
    }

    .relatorio-presenca-acoes > .botao {
        max-width: 100%;
        white-space: normal;
    }

    .relatorio-presenca-resumo {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@page relatorio-presenca-retrato {
    size: A4 portrait;
    margin: 20mm 20mm 20mm 30mm;

    @bottom-center {
        content: "Uso restrito - reunião intersetorial Educação e Assistência Social";
        font: 8pt Arial, sans-serif;
        color: #333;
    }
}

@media print {
    /*
     * A tela de consulta não oferece impressão nominal direta.
     * A versão própria exige nova passagem pela rota auditada.
     */
    .pagina-relatorio-presenca .relatorio-presenca-nominal {
        display: none !important;
    }

    .pagina-relatorio-presenca .relatorio-presenca-aviso-impressao {
        display: block !important;
    }

    body.documento-padrao.documento-retrato.documento-relatorio-presenca {
        page: relatorio-presenca-retrato;
    }

    .documento-relatorio-presenca .relatorio-presenca-finalidade {
        font-size: 9pt;
    }

    .documento-relatorio-presenca .relatorio-presenca-tabela {
        table-layout: fixed;
        border-collapse: collapse;
        width: 100%;
    }

    .documento-relatorio-presenca .relatorio-presenca-tabela th,
    .documento-relatorio-presenca .relatorio-presenca-tabela td {
        font-size: 8pt;
        line-height: 1.3;
        overflow-wrap: anywhere;
    }

    .documento-relatorio-presenca .relatorio-col-escola {
        width: 15%;
    }

    .documento-relatorio-presenca .relatorio-col-turma {
        width: 10%;
    }

    .documento-relatorio-presenca .relatorio-col-aluno {
        width: 21%;
    }

    .documento-relatorio-presenca .relatorio-col-nascimento {
        width: 12%;
    }

    .documento-relatorio-presenca .relatorio-col-percentual {
        width: 9%;
    }

    .documento-relatorio-presenca .relatorio-col-situacao {
        width: 12%;
    }

    .documento-relatorio-presenca .relatorio-col-lancamento {
        width: 12%;
    }

    .documento-relatorio-presenca thead {
        display: table-header-group;
    }

    .documento-relatorio-presenca tr {
        break-inside: avoid;
        page-break-inside: avoid;
    }

    .documento-relatorio-presenca .relatorio-presenca-totais {
        margin-top: 5mm;
    }

    .documento-relatorio-presenca .relatorio-presenca-resumo {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 2mm;
    }

    .documento-relatorio-presenca .relatorio-presenca-resumo > div {
        padding: 2mm;
        border: .5pt solid #888;
        border-radius: 0;
        break-inside: avoid;
    }

    .documento-relatorio-presenca .relatorio-presenca-resumo dt {
        font-size: 8pt;
    }

    .documento-relatorio-presenca .relatorio-presenca-resumo dd {
        font-size: 11pt;
    }

    .documento-relatorio-presenca .relatorio-presenca-observacoes {
        font-size: 8pt;
    }

    .documento-relatorio-presenca .relatorio-presenca-rodape {
        font-size: 8pt;
        break-inside: avoid;
    }
}
```

`tests/Feature/Attendance/RelatorioPresencaAllSchoolPagesOpenTest.php`

```
<?php

namespace Tests\Feature\Attendance;

use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\PresenceRegistration;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class RelatorioPresencaAllSchoolPagesOpenTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const REDE = '/m/municipio-a/sistema-presenca/relatorio';

    private const FILTRO = '?exercicio=2026&periodo=1';

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-04-06 10:00:00'));

        $this->tenant(function (): void {
            $ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'year' => 2026,
                'start_date' => '2026-02-02',
                'end_date' => '2026-12-15',
                'status' => 'active',
            ]);

            $turmaA = $this->turma($ano, self::ESCOLA_A1, 'Turma fictícia A');

            $turmaB = $this->turma($ano, self::ESCOLA_A2, 'Turma fictícia B');

            $this->ids['ano'] = $ano->id;

            $this->ids['abaixo'] = $this->aluno(
                $ano,
                $turmaA,
                'Aluno Ficticio Abaixo',
                '2018-03-01',
            );

            $this->ids['sem_chamada'] = $this->aluno(
                $ano,
                $turmaA,
                'Aluno Ficticio Sem Chamada',
                '2018-04-01',
            );

            $this->ids['pendente'] = $this->aluno(
                $ano,
                $turmaA,
                'Aluno Ficticio Pendente',
                '2018-05-01',
                null,
            );

            $this->ids['em_dia'] = $this->aluno(
                $ano,
                $turmaA,
                'Aluno Ficticio Em Dia',
                '2018-06-01',
            );

            $this->ids['fora'] = $this->aluno(
                $ano,
                $turmaA,
                'Aluno Ficticio Fora Da Faixa',
                '2023-05-01',
            );

            $this->ids['outra'] = $this->aluno(
                $ano,
                $turmaB,
                'Aluno Ficticio Outra Escola',
                '2018-07-01',
            );

            foreach (['2026-02-09', '2026-03-09'] as $dia) {
                $sessao = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(),
                    'school_class_id' => $turmaA->id,
                    'attendance_date' => $dia,
                    'recorded_by' => $this->auditFixtureUser->id,
                    'recorded_at' => now(),
                ]);

                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(),
                    'attendance_session_id' => $sessao->id,
                    'student_id' => $this->ids['abaixo'],
                    'status' => 'absent',
                ]);

                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(),
                    'attendance_session_id' => $sessao->id,
                    'student_id' => $this->ids['em_dia'],
                    'status' => 'present',
                ]);
            }
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor(
            $this->municipioA,
            $callback,
        );
    }

    private function turma(
        SchoolYear $ano,
        string $escola,
        string $nome,
    ): SchoolClass {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(),
            'school_id' => $escola,
            'school_year_id' => $ano->id,
            'name' => $nome,
            'stage' => 'Ensino Fundamental',
            'modality' => 'Regular',
            'shift' => 'Manhã',
            'status' => 'active',
        ]);
    }

    private function aluno(
        SchoolYear $ano,
        SchoolClass $turma,
        string $nome,
        string $nascimento,
        ?string $inicio = '2026-02-02',
    ): string {
        $aluno = Student::query()->create([
            'id' => (string) Str::uuid(),
            'full_name' => $nome,
            'birth_date' => $nascimento,
        ]);

        StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(),
            'student_id' => $aluno->id,
            'school_id' => $turma->school_id,
            'school_year_id' => $ano->id,
            'school_class_id' => $turma->id,
            'status' => 'active',
            'started_at' => $inicio,
        ]);

        return $aluno->id;
    }

    private function login(
        string $papel,
        array $escolas = [],
        bool $confirmar = true,
    ): User {
        $usuario = $this->criarUsuario(
            (string) Str::uuid().'@example.invalid',
        );

        $this->vincular(
            $usuario,
            $this->municipioA,
            $papel,
            $escolas,
        );

        $usuario->forceFill([
            'two_factor_secret' => self::SECRET,
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($usuario);

        if ($confirmar) {
            $this->confirmarSegundoFator();
        }

        return $usuario;
    }

    private function confirmarSegundoFator(): void
    {
        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(
                self::SECRET,
                now()->getTimestamp(),
            ),
        ])->assertRedirect();
    }

    private function urlEscola(string $escola = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$escola.'/sistema-presenca/relatorio';
    }

    private function eventos(): int
    {
        return $this->tenant(
            fn (): int => AuditLog::query()
                ->where('action', 'like', 'presenca.relatorio.%')
                ->count(),
        );
    }

    private function dump(string $nome, string $html): void
    {
        $pasta = getenv('ASTUTI_DUMP_TELAS');

        if ($pasta === false || $pasta === '') {
            return;
        }

        if (! is_dir($pasta)) {
            mkdir($pasta, 0700, true);
        }

        $html = str_replace(
            rtrim((string) config('app.url'), '/').'/',
            'file://'.public_path().'/',
            $html,
        );

        file_put_contents(
            rtrim($pasta, '/').'/'.$nome.'.html',
            preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html),
        );
    }

    public function test_gestao_municipal_ve_a_rede_e_situacoes_de_atencao(): void
    {
        $this->login('municipal_manager');

        $resposta = $this->get(self::REDE.self::FILTRO)
            ->assertOk()
            ->assertSee('Rede municipal')
            ->assertSee('Aluno Ficticio Abaixo')
            ->assertSee('Aluno Ficticio Sem Chamada')
            ->assertSee('Aluno Ficticio Pendente')
            ->assertSee('Aluno Ficticio Outra Escola')
            ->assertSee('Turma fictícia A')
            ->assertSee('Turma fictícia B')
            ->assertSee('01/03/2018')
            ->assertSee('Fevereiro')
            ->assertSee('Março')
            ->assertSee('0%')
            ->assertSee('Sem registro')
            ->assertSee('A conferir')
            ->assertSee('4 registro(s) na seleção.')
            ->assertSee('Totais por situação')
            ->assertDontSee('Aluno Ficticio Em Dia')
            ->assertDontSee('Aluno Ficticio Fora Da Faixa');

        $this->assertStringContainsString(
            'no-store',
            $resposta->headers->get('Cache-Control'),
        );

        $this->dump(
            'presenca_relatorio_rede',
            $resposta->getContent(),
        );

        $this->assertSame(1, $this->eventos());
    }

    public function test_filtro_inclui_em_dia_sem_alargar_faixa_etaria(): void
    {
        $this->login('municipal_manager');

        $this->get(self::REDE.self::FILTRO.'&incluir_em_dia=1')
            ->assertOk()
            ->assertSee('Aluno Ficticio Em Dia')
            ->assertSee('100%')
            ->assertSee('5 registro(s) na seleção.')
            ->assertDontSee('Aluno Ficticio Fora Da Faixa');
    }

    public function test_direcao_e_secretaria_veem_somente_a_propria_escola(): void
    {
        foreach (['school_director', 'school_secretary'] as $papel) {
            $this->login($papel, [self::ESCOLA_A1]);

            $resposta = $this->get($this->urlEscola().self::FILTRO)
                ->assertOk()
                ->assertSee('Aluno Ficticio Abaixo')
                ->assertSee('Aluno Ficticio Sem Chamada')
                ->assertSee('Aluno Ficticio Pendente')
                ->assertSee('3 registro(s) na seleção.')
                ->assertDontSee('Aluno Ficticio Outra Escola')
                ->assertDontSee('Turma fictícia B');

            $this->dump(
                'presenca_relatorio_escola_'.$papel,
                $resposta->getContent(),
            );

            $this->get($this->urlEscola(self::ESCOLA_A2).self::FILTRO)
                ->assertForbidden();

            $this->get(self::REDE.self::FILTRO)
                ->assertForbidden();

            $this->get(
                $this->urlEscola(self::ESCOLA_A2)
                .self::FILTRO
                .'&imprimir=1',
            )->assertForbidden();

            $this->get(
                self::REDE.self::FILTRO.'&imprimir=1',
            )->assertForbidden();
        }

        $this->assertSame(2, $this->eventos());
    }

    public function test_outro_municipio_e_professor_nao_acessam(): void
    {
        $this->login('municipal_manager');

        $this->get(
            '/m/municipio-b/sistema-presenca/relatorio'.self::FILTRO,
        )->assertForbidden();

        $this->get(
            '/m/municipio-b/escolas/'
            .self::ESCOLA_B1
            .'/sistema-presenca/relatorio'
            .self::FILTRO,
        )->assertForbidden();

        $this->get(
            '/m/municipio-b/sistema-presenca/relatorio'
            .self::FILTRO
            .'&imprimir=1',
        )->assertForbidden();

        foreach (['teacher', 'school_coordinator'] as $papel) {
            $this->login($papel, [self::ESCOLA_A1]);

            $this->get($this->urlEscola().self::FILTRO)
                ->assertForbidden();

            $this->get($this->urlEscola().self::FILTRO.'&imprimir=1')
                ->assertForbidden();

            $this->get(self::REDE.self::FILTRO)
                ->assertForbidden();
        }

        $this->assertSame(0, $this->eventos());
    }

    public function test_consulta_e_impressao_exigem_segundo_fator_recente(): void
    {
        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
            confirmar: false,
        );

        $this->get($this->urlEscola().self::FILTRO)
            ->assertRedirect(route('two-factor.challenge'));

        $this->get($this->urlEscola().self::FILTRO.'&imprimir=1')
            ->assertRedirect(route('two-factor.challenge'));

        $this->confirmarSegundoFator();

        $this->travel(16)->minutes();

        $this->get($this->urlEscola().self::FILTRO)
            ->assertRedirect(route('two-factor.challenge'));

        $this->get($this->urlEscola().self::FILTRO.'&imprimir=1')
            ->assertRedirect(route('two-factor.challenge'));

        $this->assertSame(0, $this->eventos());
    }

    public function test_rotas_exigem_segundo_fator_sem_bypass(): void
    {
        $middleware = \App\Http\Middleware\RequireConfirmedTwoFactor::class
            .':'
            .\App\Http\Middleware\RequireConfirmedTwoFactor::RECENT
            .','
            .\App\Http\Middleware\RequireConfirmedTwoFactor::WITHOUT_BYPASS;

        foreach (['presence.report', 'school.presence.report'] as $nome) {
            $rota = app('router')->getRoutes()->getByName($nome);

            $this->assertNotNull($rota);
            $this->assertContains($middleware, $rota->gatherMiddleware());
        }
    }

    public function test_periodos_e_parametros_invalidos_retornam_422(): void
    {
        $this->login('municipal_manager');

        foreach ([
            '?periodo=0',
            '?periodo=6',
            '?periodo=-1',
            '?periodo=1.5',
            '?periodo=texto',
            '?exercicio=texto',
            '?incluir_em_dia=2',
            '?imprimir=2',
        ] as $query) {
            $this->get(self::REDE.$query)
                ->assertStatus(422);

            $this->get($this->urlEscola().$query)
                ->assertStatus(422);
        }

        $this->assertSame(0, $this->eventos());
    }

    public function test_marcacao_existente_e_reaproveitada_sem_alterar_registro(): void
    {
        $this->login('school_secretary', [self::ESCOLA_A1]);

        $this->post(
            '/m/municipio-a/escolas/'
            .self::ESCOLA_A1
            .'/sistema-presenca',
            [
                'aluno' => $this->ids['abaixo'],
                'ano_letivo' => $this->ids['ano'],
                'periodo' => 1,
                'lancado' => '1',
            ],
        )->assertRedirect();

        $antes = $this->tenant(
            fn (): array => PresenceRegistration::query()
                ->sole()
                ->toArray(),
        );

        $resposta = $this->get($this->urlEscola().self::FILTRO)
            ->assertOk()
            ->assertSee('Aluno Ficticio Abaixo')
            ->assertSee('Marcado')
            ->assertSee('Não marcado')
            ->assertSee('não constitui recibo ou confirmação do MEC');

        $this->assertMatchesRegularExpression(
            '/<tr\b[^>]*>(?:(?!<\/tr>).)*Aluno Ficticio Abaixo(?:(?!<\/tr>).)*<td>\s*Marcado\s*<\/td>/s',
            $resposta->getContent(),
        );

        $depois = $this->tenant(
            fn (): array => PresenceRegistration::query()
                ->sole()
                ->toArray(),
        );

        $this->assertSame($antes, $depois);
    }

    public function test_consulta_e_impressao_sao_auditadas_sem_dados_nominais(): void
    {
        $usuario = $this->login(
            'school_director',
            [self::ESCOLA_A1],
        );

        $this->get($this->urlEscola().self::FILTRO)
            ->assertOk();

        $this->get($this->urlEscola().self::FILTRO.'&imprimir=1')
            ->assertOk();

        $logs = $this->tenant(
            fn () => AuditLog::query()
                ->where('action', 'like', 'presenca.relatorio.%')
                ->get(),
        );

        $this->assertCount(2, $logs);

        $this->assertEqualsCanonicalizing(
            [
                'presenca.relatorio.viewed',
                'presenca.relatorio.print_requested',
            ],
            $logs->pluck('action')->all(),
        );

        foreach ($logs as $log) {
            $this->assertSame($usuario->id, $log->user_id);
            $this->assertSame('presenca_lista', $log->auditable_type);
            $this->assertSame(self::ESCOLA_A1, $log->auditable_id);
            $this->assertNull($log->before);

            $this->assertEquals([
                'school_id' => self::ESCOLA_A1,
                'exercicio' => 2026,
                'periodo' => 1,
                'quantidade_linhas' => 3,
            ], $log->after);

            foreach ($this->ids as $id) {
                $this->assertStringNotContainsString(
                    $id,
                    json_encode($log->after, JSON_THROW_ON_ERROR),
                );
            }
        }

        $json = $logs->toJson();

        $this->assertStringNotContainsString('Aluno Ficticio', $json);
        $this->assertStringNotContainsString('2018-03-01', $json);
        $this->assertStringNotContainsString('source_hash', $json);
    }

    public function test_impressao_a4_retrato_com_cabecalho_rodape_e_totais(): void
    {
        $this->login(
            'school_director',
            [self::ESCOLA_A1],
        );

        $resposta = $this->get(
            $this->urlEscola().self::FILTRO.'&imprimir=1',
        )
            ->assertOk()
            ->assertSee($this->municipioA->legal_name)
            ->assertSee('1º período (fevereiro e março)')
            ->assertSee('06/04/2026 10:00')
            ->assertSee('Aluno Ficticio Abaixo')
            ->assertSee('Totais por situação')
            ->assertSee('Uso restrito - reunião intersetorial Educação e Assistência Social')
            ->assertSee('documento-retrato')
            ->assertSee('documento-relatorio-presenca')
            ->assertSee('documento-imprimir.js')
            ->assertDontSee('Aluno Ficticio Outra Escola')
            ->assertDontSee('Menu principal');

        $this->assertStringContainsString(
            'no-store',
            $resposta->headers->get('Cache-Control'),
        );

        $css = file_get_contents(
            public_path('css/presenca-relatorio-periodo.css'),
        );

        $this->assertMatchesRegularExpression(
            '/@page relatorio-presenca-retrato\s*\{\s*size:\s*A4 portrait;\s*margin:\s*20mm 20mm 20mm 30mm;/',
            $css,
        );

        $this->dump(
            'presenca_relatorio_impressao_escola',
            $resposta->getContent(),
        );

        $this->login('municipal_manager');

        $rede = $this->get(self::REDE.self::FILTRO.'&imprimir=1')
            ->assertOk()
            ->assertSee('Rede municipal')
            ->assertSee('Aluno Ficticio Abaixo')
            ->assertSee('Aluno Ficticio Outra Escola')
            ->assertSee('Totais por situação');

        $this->dump(
            'presenca_relatorio_impressao_rede',
            $rede->getContent(),
        );

        $this->assertSame(2, $this->eventos());
    }

    public function test_relatorio_nao_entrega_campos_fora_da_finalidade(): void
    {
        $this->login('municipal_manager');

        foreach (['', '&imprimir=1'] as $formato) {
            $html = $this->get(self::REDE.self::FILTRO.$formato)
                ->assertOk()
                ->getContent();

            foreach ([
                'name="nis"',
                'name="beneficiario"',
                'name="motivo_ausencia"',
                'name="diagnostico"',
                'name="deficiencia"',
                'name="source_hash"',
                ...array_values($this->ids),
            ] as $proibido) {
                $this->assertStringNotContainsString(
                    $proibido,
                    $html,
                );
            }
        }
    }

    public function test_links_estao_disponiveis_nas_telas_existentes(): void
    {
        $this->login('municipal_manager');

        $this->get('/m/municipio-a/sistema-presenca?periodo=1')
            ->assertOk()
            ->assertSee('Relatório por período')
            ->assertSee(self::REDE, false);

        $this->login(
            'school_secretary',
            [self::ESCOLA_A1],
        );

        $this->get(
            '/m/municipio-a/escolas/'
            .self::ESCOLA_A1
            .'/sistema-presenca?periodo=1',
        )
            ->assertOk()
            ->assertSee('Relatório por período')
            ->assertSee($this->urlEscola(), false);
    }
}
```

`/tmp/aplicar_relatorio_presenca.py` (script auxiliar, não integrar ao repositório)

```
#!/usr/bin/env python3    )    substituir(        catalogo,        (            "        ['Acompanhamento', 'school.presence.index', "            "'Sistema Presença da escola', 'escola', 'gerir', "            "'bolsa família'],\n"        ),        (            "        ['Acompanhamento', 'school.presence.index', "            "'Sistema Presença da escola', 'escola', 'gerir', "            "'bolsa família'],\n"            "        ['Acompanhamento', 'school.presence.report', "            "'Relatório por período do Sistema Presença', "            "'escola', 'gerir', 'bolsa família frequência cras "            "assistência social reunião intersetorial'],\n"        ),    )    # 5. Link na tela municipal.    rede = "resources/views/presence/network.blade.php"    substituir(        rede,        (            '    <section class="folha" '            'aria-labelledby="titulo-conferencia-presenca">\n'        ),        (            '    <section class="folha" '            'aria-labelledby="titulo-relatorio-presenca">\n'            '        <div class="folha-corpo">\n'            '            <h2 id="titulo-relatorio-presenca">'            'Relatório por período</h2>\n'            '            <p>Relação nominal de frequência para reunião '            'intersetorial da Educação com a Assistência Social e o CRAS.'            '</p>\n'            '            <a class="botao secundario" '            'href="{{ route(\'presence.report\', ['            '\'municipio\' => $municipality->slug, '            '\'exercicio\' => $ano?->year, '            '\'periodo\' => $periodo]) }}">'            'Abrir relatório por período</a>\n'            '        </div>\n'            '    </section>\n'            '\n'            '    <section class="folha" '            'aria-labelledby="titulo-conferencia-presenca">\n'        ),    )    # 6. Link na tela da escola.    escola = "resources/views/presence/school.blade.php"
```

**O que ficou de fora e ressalvas para revisão:**

- Nenhuma migração, NIS, identificação de beneficiário, exportador de arquivos, integração externa, motivo de falta, saúde ou deficiência.
- Nenhuma alteração em `PresenceRegistration`, `AuditTrail`, permissões, infraestrutura, `.github` ou `HISTORICO.md`.
- `ConferenciaPresencaController` foi utilizado como referência de validação e impressão, sem alterar sua apuração federal.
- Os seis arquivos existentes são reconstruídos integralmente pelo script auxiliar a partir da base `0e09ec0`, evitando reproduzir centenas de linhas inalteradas nesta resposta.
- A auditoria registra a abertura da versão para impressão, não a efetiva impressão física, que não pode ser comprovada pelo servidor.
- Pint, PHPUnit, teste funcional do bypass, conferência visual das margens, geração de PDF de ensaio e CI não foram executados. O código permanece sujeito à revisão e homologação do programador-chefe.
- Nenhum commit, PR, merge ou implantação foi realizado.
