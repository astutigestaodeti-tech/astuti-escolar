@extends('layouts.municipal')

@section('title', 'Painel da rede')
@section('body-class', 'pagina-painel-rede')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/painel-rede.css') }}?v={{ filemtime(public_path('css/painel-rede.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Painel da rede</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Secretaria Municipal de Educação</span>
            <h1>Painel da rede</h1>
            <p>Indicadores de todas as escolas ativas, para identificar prioridades de acompanhamento.</p>
        </div>
        @if ($year)
            <span class="marcador">Ano letivo {{ $year->year }} - {{ $reference->label() }}</span>
        @else
            <span class="marcador">{{ $reference->label() }}</span>
        @endif
    </div>

    <section class="folha" aria-label="Referência anual">
        <div class="folha-corpo">
            <form method="GET" action="{{ route('network.panel.index', ['municipio' => $municipality->slug]) }}" class="formulario-acoes">
                <div class="formulario-campo">
                    <label class="rotulo" for="filtro-ano-anual">Ano letivo</label>
                    <select class="entrada" id="filtro-ano-anual" name="ano" required>
                        @if ($year === null)
                            <option value="" selected>Selecione o ano</option>
                        @endif
                        @foreach ($years as $option)
                            <option value="{{ $option->id }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>
                        @endforeach
                    </select>
                </div>
                <input type="hidden" name="ordenar" value="{{ $order }}">
                <button class="botao secundario" type="submit">Consultar</button>
            </form>
            <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
            @can('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality])
                <div class="acoes-linha">
                    <a class="botao secundario" href="{{ route('tce.indicators', ['municipio' => $municipality->slug, 'ano' => $year?->id]) }}">Indicadores protegidos TCE-SP</a>
                </div>
            @endcan
        </div>
    </section>

    <section class="folha" aria-labelledby="titulo-resumo-rede">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-resumo-rede">Indicadores anuais - {{ $year?->year ?? 'sem ano' }}</h2><p>Soma das unidades escolares ativas. Alunos e usuários do transporte são distintos por escola; a soma da rede não é uma contagem de pessoas únicas.</p></div>
        </div>
        <div class="folha-corpo">
            <dl class="painel-rede-resumo">
                <div><dt>Alunos ativos</dt><dd>{{ $totals['students'] }}</dd></div>
                <div><dt>Matrículas ativas</dt><dd>{{ $totals['enrollments'] }}</dd></div>
                <div><dt>Turmas ativas</dt><dd>{{ $totals['classes'] }}</dd></div>
                <div><dt>Alertas de faltas</dt><dd>{{ $totals['alerts'] }}</dd></div>
                <div><dt>Usuários do transporte</dt><dd>{{ $totals['transport'] }}</dd></div>
                <div><dt>Transporte sem rota</dt><dd>{{ $totals['without_route'] }}</dd></div>
                <div><dt>Calendários abaixo de 200 dias</dt><dd>{{ $totals['calendar_below_minimum'] }}</dd></div>
            </dl>
        </div>
    </section>

    <section class="folha" aria-labelledby="titulo-cadastral-rede">
        <div class="folha-cabecalho"><div><h2 id="titulo-cadastral-rede">Indicadores cadastrais</h2><p>Pendências por pessoa na escola, sem filtro anual; cadastro atual das unidades.</p></div></div>
        <div class="folha-corpo">
            <dl class="painel-rede-resumo">
                <div><dt>Escolas</dt><dd>{{ $totals['schools'] }}</dd></div>
                <div><dt>Sem responsável</dt><dd>{{ $totals['without_guardian'] }}</dd></div>
                <div><dt>Possíveis cadastros repetidos</dt><dd>{{ $totals['repeated'] }}</dd></div>
                <div><dt>Cadastros com pendência</dt><dd>{{ $totals['pendencies'] }}</dd></div>
                <div><dt>Escolas sem mapa</dt><dd>{{ $totals['unmapped'] }}</dd></div>
            </dl>
        </div>
    </section>

    <section class="folha" aria-labelledby="titulo-hoje-rede">
        <div class="folha-cabecalho"><div><h2 id="titulo-hoje-rede">Hoje na escola - resumo da rede</h2><p>Referência de hoje: {{ ($todayReference->year ? $todayReference->year->year.' - ' : '').$todayReference->label() }}. Prioridades atuais, independentes da consulta anual acima. Contagens da equipe em grupos pequenos são protegidas.</p></div></div>
        <div class="folha-corpo">
            @forelse ($rows as $row)
                <div class="hoje-rede-unidade">
                    <h3><a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $row['school']->id]) }}#hoje-na-escola">{{ $row['school']->name }}</a></h3>
                    @if ($row['today'] === [])
                        <p>Tudo em dia</p>
                    @else
                        <ul class="hoje-lista">
                            @foreach ($row['today'] as $type => $item)
                                <li><strong>{{ $item['count'] ?? 'Protegido' }}</strong> - <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $row['school']->id]) }}#hoje-na-escola-{{ $type }}">{{ \App\Schools\TodayAtSchool::LABELS[$type] }}</a></li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @empty
                <p>Nenhuma escola ativa.</p>
            @endforelse
        </div>
    </section>

    <section class="folha painel-rede-unidades" aria-labelledby="titulo-unidades-rede">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-unidades-rede">Escolas da rede - {{ $year?->year ?? 'sem ano' }}</h2><p>Contagens anuais; pendências e mapa são cadastrais. O atalho do cadastro de transporte é geral, não um relatório anual.</p></div>
        </div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('network.panel.index', ['municipio' => $municipality->slug]) }}" class="painel-rede-filtros">
                @if ($year)
                    <input type="hidden" name="ano" value="{{ $year->id }}">
                @endif
                <label for="ordenar-painel-rede">Ordenar escolas
                    <select name="ordenar" id="ordenar-painel-rede">
                        <option value="alertas" @selected($order === 'alertas')>Mais alertas de faltas</option>
                        <option value="pendencias" @selected($order === 'pendencias')>Mais pendências</option>
                        <option value="nome" @selected($order === 'nome')>Nome da escola</option>
                    </select>
                </label>
                <button class="botao secundario" type="submit">Ordenar</button>
            </form>
            @if ($year === null)
                <p class="texto-ajuda">Não há ano letivo em andamento. Dias previstos e alertas de faltas dependem do cadastro do ano letivo.</p>
            @endif
        </div>

        @if ($rows->isEmpty())
            <div class="folha-corpo"><p>Nenhuma escola ativa foi encontrada.</p></div>
        @else
            <div class="rolagem painel-rede-rolagem">
                <table class="tabela painel-rede-tabela">
                    <thead>
                        <tr>
                            <th scope="col">Escola</th>
                            <th scope="col">Alunos ativos</th>
                            <th scope="col">Matrículas ativas</th>
                            <th scope="col">Turmas ativas</th>
                            <th scope="col">Alertas de faltas</th>
                            <th scope="col">Pendências cadastrais</th>
                            <th scope="col">Transporte</th>
                            <th scope="col">Sem rota</th>
                            <th scope="col">Dias letivos previstos</th>
                            <th scope="col">Mapa</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $item)
                            @php
                                $params = ['municipio' => $municipality->slug, 'escola' => $item['school']->id];
                            @endphp
                            <tr>
                                <th scope="row"><a href="{{ route('schools.show', $params) }}">{{ $item['school']->name }}</a></th>
                                <td>{{ $item['students'] }}</td>
                                <td>
                                    @if ($year && $item['enrollments'] > 0)
                                        <a href="{{ route('school.enrollments.index', [...$params, 'ano_letivo' => $year->year]) }}">{{ $item['enrollments'] }}</a>
                                    @else
                                        {{ $item['enrollments'] }}
                                    @endif
                                </td>
                                <td><a href="{{ route('school.classes.index', [...$params, 'ano' => $year?->id]) }}">{{ $item['classes'] }}</a></td>
                                <td><a href="{{ route('school.absences.index', [...$params, 'ano' => $year?->id]) }}" @if ($item['alerts'] > 0) class="painel-rede-atencao" @endif>{{ $item['alerts'] }}</a></td>
                                <td><a href="{{ route('school.pendencies.index', $params) }}" @if ($item['pendencies'] > 0) class="painel-rede-atencao" @endif>{{ $item['pendencies'] }}</a></td>
                                <td>{{ $item['transport'] }}<br><a href="{{ route('school.transport.routes.index', $params) }}">Cadastro geral</a></td>
                                <td @if ($item['without_route'] > 0) class="painel-rede-atencao" @endif>{{ $item['without_route'] }}</td>
                                <td>
                                    <a href="{{ route('school.calendar.index', [...$params, 'ano' => $year?->id]) }}" @if ($item['planned_days'] !== null && $item['planned_days'] < 200) class="painel-rede-atencao" @endif>
                                        {{ $item['planned_days'] ?? 'Não informado' }}
                                        @if ($item['planned_days'] !== null && $item['planned_days'] < 200)<span class="sr-only">, abaixo de 200</span>@endif
                                    </a>
                                </td>
                                <td>
                                    <a href="{{ route('schools.geo.edit', $params) }}">{{ $item['mapped'] ? 'Marcada' : 'Não marcada' }}</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
