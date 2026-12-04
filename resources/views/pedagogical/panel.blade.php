@extends('layouts.municipal')

@section('title', 'Gestão pedagógica')
@section('body-class', 'pagina-gestao-pedagogica')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/gestao-pedagogica.css') }}?v={{ filemtime(public_path('css/gestao-pedagogica.css')) }}">
@endpush

@section('trilha')
    @if ($school)
        <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    @else
        <a href="{{ route('network.panel.index', ['municipio' => $municipality->slug]) }}">Painel da rede</a>
    @endif
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Gestão pedagógica</span>
@endsection

@section('content')
    <div class="folha-titulo"><div><span class="contexto">{{ $school?->name ?? 'Secretaria Municipal de Educação' }}</span><h1>Gestão pedagógica</h1><p>Conselhos, distorção idade-série e dias de aula previstos e registrados.</p></div></div>
    <section class="folha">
        <div class="folha-corpo">
            <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
            <form method="GET" class="pedagogico-filtros">
                <label>Ano letivo <select name="ano" class="entrada" required>
                    @if ($year === null)
                        <option value="" selected>Selecione o ano</option>
                    @endif
                    @foreach ($years as $y)
                        <option value="{{ $y->id }}" @selected($year?->id === $y->id)>{{ $y->year }}</option>
                    @endforeach
                </select></label>
                @if ($school && Gate::allows('viewEquity', [$school, $municipality]))<label class="pedagogico-marcar"><input type="checkbox" name="nominal" value="1" @checked($nominal)> Mostrar lista nominal de distorção</label>@endif
                <button class="botao secundario">Consultar</button>
            </form>
        </div>
    </section>
    @if ($data !== null)
        <section class="folha pedagogico-secao">
            <div class="folha-cabecalho"><div><h2>Distorção idade-série - estimativa interna</h2><p>Não é a taxa oficial do Inep. Idade acima da recomendada no início cadastrado do ano letivo. Ensino Fundamental e Ensino Médio regulares seriados; sem inferência por texto.</p></div></div>
            <div class="folha-corpo">
                <p>Referência etária provisória: {{ $data['age_reference']?->format('d/m/Y') ?? 'Não informada' }}. Visão operacional: matrículas com situação ativa atualmente, não o retrato do Censo.</p>
                @if (! $school)
                    <p class="texto-ajuda">Proteção de pequenas contagens: menos de {{ \App\Academics\SmallCellSuppression::LIMITE_PUBLICACAO }}; Suprimido indica proteção complementar. Percentuais com parcelas ocultas não são divulgados. O detalhamento pode ser reduzido para impedir deduções.</p>
                @endif
                @if ($data['show_counts'])
                    <p>Total operacional: {{ $data['total'] }} = {{ $data['eligible'] }} classificados + {{ $data['unclassified'] }} fora do cálculo.</p>
                    <p><strong>{{ $data['distorted'] }} de {{ $data['eligible'] }}</strong> matrículas classificadas com distorção ({{ $data['rate_label'] }}). {{ $data['unclassified'] }} fora do cálculo ou sem dados.</p>
                    @if ($data['show_reasons'])
                        <ul class="pedagogico-notas">
                            @foreach (\App\Academics\DistorcaoIdadeSerie::MOTIVOS as $key => $label)
                                @if (! $school || $data['reasons'][$key] !== 0)<li>{{ $label }}: {{ $data['reasons'][$key] }}</li>@endif
                            @endforeach
                        </ul>
                    @else
                        <p>Motivos não divulgados para evitar dedução de pequenas contagens.</p>
                    @endif
                @else
                    <p>Total operacional: {{ $data['total'] }}. Detalhamento não divulgado para evitar dedução de pequenas contagens.</p>
                @endif
            </div>
        </section>
        @php($historical = $data['census_universe'])
        <section class="folha pedagogico-secao">
            <div class="folha-cabecalho"><div><h2>Distorção idade-série - estimativa na referência do Censo</h2><p>Reconstrução conservadora, não é a taxa oficial do Inep. Referência do universo: {{ $historical['reference']->format('d/m/Y') }}.</p></div></div>
            <div class="folha-corpo">
                @if (! $historical['available'])
                    <p>A data de referência do Censo deste ano ainda não chegou. Não há retrato histórico disponível.</p>
                @else
                    @if ($historical['show_counts'])
                        <p>Universo de vínculos candidatos: {{ $historical['total'] }} = {{ $historical['eligible'] }} classificados + {{ $historical['unclassified'] }} fora do cálculo.</p>
                        <p><strong>{{ $historical['distorted'] }} de {{ $historical['eligible'] }}</strong> classificados com distorção ({{ $historical['rate_label'] }}).</p>
                        <p class="texto-ajuda">Vínculos sem início ou com série não comprovada não entram na taxa. Conflitos são contados como vínculos fora do cálculo, não como alunos classificados.</p>
                        @if ($historical['show_reasons'])
                            <ul class="pedagogico-notas">
                                @foreach (\App\Academics\CensusAgeGradeUniverse::MOTIVOS as $key => $label)
                                    @if (! $school || $historical['reasons'][$key] !== 0)<li>{{ $label }}: {{ $historical['reasons'][$key] }}</li>@endif
                                @endforeach
                            </ul>
                        @else
                            <p>Motivos não divulgados para evitar dedução de pequenas contagens.</p>
                        @endif
                        @if (collect($historical['schools'])->contains(fn ($row) => ! $row['show_counts']))
                            <p>Detalhamento por escola não divulgado para evitar dedução de pequenas contagens.</p>
                        @endif
                        @foreach ($historical['schools'] as $row)
                            @if ($row['show_counts'] && (! $school || $row['total'] !== 0))
                                <h3>{{ $row['school']->name }}</h3>
                                <p>{{ $row['total'] }} vínculos candidatos = {{ $row['eligible'] }} classificados + {{ $row['unclassified'] }} fora do cálculo; {{ $row['distorted'] }} com distorção.</p>
                                @if ($row['show_reasons'])
                                    <ul class="pedagogico-notas">
                                        @foreach (\App\Academics\CensusAgeGradeUniverse::MOTIVOS as $key => $label)
                                            @if (! $school || $row['reasons'][$key] !== 0)<li>{{ $label }}: {{ $row['reasons'][$key] }}</li>@endif
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                        @endforeach
                    @else
                        <p>Universo de vínculos candidatos: {{ $historical['total'] }}. Detalhamento não divulgado para evitar dedução de pequenas contagens.</p>
                    @endif
                @endif
            </div>
        </section>
        @foreach ($data['schools'] as $unit)
            <section class="folha pedagogico-secao">
                <div class="folha-cabecalho">
                    <div><h2>{{ $unit['school']->name }}</h2><p>Visão operacional atual: @if ($unit['show_counts']){{ $unit['distorted'] }} de {{ $unit['eligible'] }} matrículas classificadas com distorção; {{ $unit['unclassified'] }} fora do cálculo ou sem dados.@else Detalhamento não divulgado para evitar dedução de pequenas contagens.@endif</p></div>
                    @if (! $school)<a class="botao secundario" href="{{ route('pedagogical.school', ['municipio' => $municipality->slug, 'escola' => $unit['school']->id, 'ano' => $year->id]) }}">Detalhar escola</a>@endif
                </div>
                <div class="folha-corpo">
                    @if ($unit['show_reasons'] && $unit['unclassified'] !== 0)
                        <h3>Fora do cálculo por motivo</h3>
                        <ul class="pedagogico-notas">
                            @foreach (\App\Academics\DistorcaoIdadeSerie::MOTIVOS as $key => $label)
                                @if (! $school || $unit['reasons'][$key] !== 0)<li>{{ $label }}: {{ $unit['reasons'][$key] }}</li>@endif
                            @endforeach
                        </ul>
                    @endif
                    <h3>Conselhos concluídos</h3>
                    <ul class="pedagogico-notas">
                        @forelse ($unit['summary'] as $summary)
                            <li>{{ $summary['period']->number }}º {{ $summary['period']->kind }}: {{ $summary['completed'] }} de {{ $summary['total'] }}</li>
                        @empty
                            <li>Não há períodos cadastrados.</li>
                        @endforelse
                    </ul>
                </div>
                <div class="rolagem">
                    <table class="tabela">
                        <thead><tr><th scope="col">Turma</th><th scope="col">Período</th><th scope="col">Conselho</th><th scope="col">Previstas</th><th scope="col">Dadas</th><th scope="col">Com conteúdo registrado</th><th scope="col">Situação</th><th scope="col">Distorção</th></tr></thead>
                        <tbody>
                            @foreach ($unit['classes'] as $row)
                                @forelse ($row['periods'] as $p)
                                    <tr>
                                        <th scope="row">{{ $row['class']->name }}</th><td>{{ $p['period']->number }}º {{ $p['period']->kind }}</td>
                                        <td>
                                            {{ \App\Models\Tenant\ClassCouncil::STATUSES[$p['council']] }}
                                            @if (! $municipal && $school)<a href="{{ route('pedagogical.council.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $row['class']->id, 'periodo' => $p['period']->id]) }}">Abrir</a>@endif
                                        </td>
                                        <td>{{ $p['previstas'] }}</td><td>{{ $p['dadas'] }} @if ($p['fora_calendario']) ({{ $p['fora_calendario'] }} fora do calendário) @endif</td>
                                        <td>{{ $p['com_conteudo'] }}</td>
                                        <td>{{ ucfirst($p['situacao']) }} @if ($p['faltantes']) ({{ $p['faltantes'] }} dias sem chamada) @endif</td>
                                        <td>@if ($row['show_counts']){{ $row['distorted'] }} de {{ $row['eligible'] }}; {{ $row['unclassified'] }} fora do cálculo @if ($row['suggested']) (etapa a confirmar) @endif @else Não divulgado @endif</td>
                                    </tr>
                                @empty
                                    <tr><th scope="row">{{ $row['class']->name }}</th><td colspan="6">Sem períodos cadastrados</td><td>@if ($row['show_counts']){{ $row['distorted'] }} de {{ $row['eligible'] }}; {{ $row['unclassified'] }} fora do cálculo @if ($row['suggested']) (etapa a confirmar) @endif @else Não divulgado @endif</td></tr>
                                @endforelse
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($nominal)
                    <div class="folha-corpo">
                        <h3>Lista nominal de distorção</h3>
                        @foreach ($unit['classes'] as $row)
                            @if ($row['names'] !== [])
                                <h4>{{ $row['class']->name }}</h4>
                                <ul>@foreach ($row['names'] as $n)<li>{{ $n['nome'] }}: {{ $n['idade'] }} anos (esperada: {{ $n['esperada'] }})</li>@endforeach</ul>
                            @endif
                        @endforeach
                    </div>
                @endif
            </section>
        @endforeach
        <p class="texto-ajuda">Aulas dadas são sessões de frequência, não horas-aula. Com conteúdo registrado conta datas distintas do período, mesmo sem chamada. Hoje ainda pode receber chamada; dias vencidos sem sessão geram atraso.</p>
    @else
        <section class="folha pedagogico-secao"><div class="folha-corpo"><p>Cadastre um ano letivo para consultar os indicadores.</p></div></section>
    @endif
@endsection
