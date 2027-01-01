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
    @php
        $slug = $municipality->slug;
        $tabela = fn (string $ordem = 'alertas'): string => route('network.panel.index', array_filter(['municipio' => $slug, 'ano' => $year?->id, 'ordenar' => $ordem])).'#escolas-da-rede';
        $tomPendencia = fn (int $valor, string $forte = 'ouro'): string => $valor > 0 ? $forte : 'verde';
        $anuais = [
            ['Alunos ativos', $totals['students'], 'alunos', 'azul', $tabela('nome'), 'Por escola, na tabela abaixo'],
            ['Matrículas ativas', $totals['enrollments'], 'matriculas', 'petroleo', $tabela('nome'), 'Matrículas em andamento no ano'],
            ['Turmas ativas', $totals['classes'], 'turmas', 'petroleo', $tabela('nome'), 'Turmas abertas no ano'],
            ['Alertas de faltas', $totals['alerts'], 'alerta', $tomPendencia($totals['alerts'], 'vermelho'), $tabela('alertas'), $totals['alerts'] > 0 ? 'Abrir as escolas com mais alertas' : 'Nenhum alerta no momento'],
            ['Usuários do transporte', $totals['transport'], 'acompanhar', 'azul', $tabela('nome'), 'Alunos com transporte escolar'],
            ['Transporte sem rota', $totals['without_route'], 'alerta', $tomPendencia($totals['without_route']), $tabela('nome'), $totals['without_route'] > 0 ? 'Alunos sem rota definida' : 'Todos com rota'],
            ['Calendários abaixo de 200 dias', $totals['calendar_below_minimum'], 'calendario', $tomPendencia($totals['calendar_below_minimum']), $tabela('nome'), $totals['calendar_below_minimum'] > 0 ? 'Escolas a revisar o calendário' : 'Calendários completos'],
        ];
        $cadastrais = [
            ['Escolas', $totals['schools'], 'escola', 'petroleo', route('schools.index', ['municipio' => $slug]), 'Unidades ativas da rede'],
            ['Sem responsável', $totals['without_guardian'], 'alunos', $tomPendencia($totals['without_guardian'], 'vermelho'), $tabela('pendencias'), $totals['without_guardian'] > 0 ? 'Alunos sem responsável legal' : 'Todos com responsável'],
            ['Possíveis cadastros repetidos', $totals['repeated'], 'ficha', $tomPendencia($totals['repeated']), $tabela('pendencias'), $totals['repeated'] > 0 ? 'Conferir e unificar' : 'Nenhum repetido'],
            ['Cadastros com pendência', $totals['pendencies'], 'conferir', $tomPendencia($totals['pendencies']), $tabela('pendencias'), $totals['pendencies'] > 0 ? 'Abrir as escolas com mais pendências' : 'Cadastros em dia'],
            ['Escolas sem mapa', $totals['unmapped'], 'escola', $tomPendencia($totals['unmapped']), $tabela('nome'), $totals['unmapped'] > 0 ? 'Marcar a localização da escola' : 'Todas no mapa'],
        ];
        $maiorMatricula = max(1, (int) $rows->max('enrollments'));
        $maiorAtencao = max(1, (int) $rows->max('alerts'), (int) $rows->max('pendencies'));
        $porMatricula = $rows->sortByDesc('enrollments')->values();
    @endphp

    <div class="folha-titulo painel-rede-titulo">
        <div>
            <span class="contexto">Secretaria Municipal de Educação</span>
            <h1>Painel da rede</h1>
            <p>Indicadores de todas as escolas ativas, para identificar prioridades de acompanhamento.</p>
        </div>
        <div class="painel-rede-barra">
            <form method="GET" action="{{ route('network.panel.index', ['municipio' => $slug]) }}" class="painel-rede-ano" aria-label="Referência anual">
                <label class="rotulo" for="filtro-ano-anual"><x-icon name="calendario" :size="16" /> Ano letivo</label>
                <select class="entrada" id="filtro-ano-anual" name="ano" required>
                    @if ($year === null)
                        <option value="" selected>Selecione o ano</option>
                    @endif
                    @foreach ($years as $option)
                        <option value="{{ $option->id }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>
                    @endforeach
                </select>
                <input type="hidden" name="ordenar" value="{{ $order }}">
                <button class="botao secundario" type="submit">Consultar</button>
            </form>
            @can('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality])
                <a class="botao secundario" href="{{ route('network.panel.index', array_filter(['municipio' => $slug, 'ano' => $year?->id, 'ordenar' => $order, 'imprimir' => 1])) }}"><x-icon name="imprimir" :size="16" /> Resumo numa folha (A4)</a>
                <a class="botao secundario" href="{{ route('reports.vacancies', ['municipio' => $slug, 'ano' => $year?->id]) }}"><x-icon name="turmas" :size="16" /> Mapa de vagas</a>
                <a class="botao secundario" href="{{ route('tce.indicators', ['municipio' => $slug, 'ano' => $year?->id]) }}"><x-icon name="escudo" :size="16" /> Indicadores para o TCE-SP</a>
            @endcan
            <span class="marcador">{{ $year ? 'Ano letivo '.$year->year.' - ' : '' }}{{ $reference->label() }}</span>
        </div>
    </div>

    <section class="painel-rede-atencao-bloco {{ $attention === [] ? 'tudo-certo' : '' }}" aria-labelledby="titulo-atencao-rede">
        <h2 id="titulo-atencao-rede"><x-icon name="{{ $attention === [] ? 'conferir' : 'alerta' }}" :size="20" /> {{ $attention === [] ? 'Tudo em dia na rede' : 'Precisa de atenção' }}</h2>
        @if ($attention === [])
            <p>Nenhum alerta de faltas, cadastro pendente, transporte sem rota ou calendário incompleto no momento.</p>
        @else
            <ul class="painel-rede-atencao-lista">
                @foreach ($attention as $item)
                    <li class="tom-{{ $item['tom'] }}">
                        <a href="{{ $item['url'] }}">
                            <strong class="numero">{{ $item['total'] }}</strong>
                            <span><span class="titulo">{{ $item['rotulo'] }}</span><span class="detalhe">{{ $item['detalhe'] }}</span></span>
                            <x-icon name="seta" :size="16" />
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="folha" aria-labelledby="titulo-resumo-rede">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-resumo-rede">Indicadores anuais - {{ $year?->year ?? 'sem ano' }}</h2><p>Soma das unidades escolares ativas. Alunos e usuários do transporte são distintos por escola; a soma da rede não é uma contagem de pessoas únicas.</p></div>
        </div>
        <div class="folha-corpo">
            <ul class="painel-rede-cartoes">
                @foreach ($anuais as [$rotulo, $valor, $icone, $tom, $url, $detalhe])
                    <li class="painel-rede-cartao tom-{{ $tom }}">
                        <a href="{{ $url }}">
                            <span class="icone"><x-icon :name="$icone" :size="22" /></span>
                            <span class="corpo"><span class="titulo">{{ $rotulo }}</span><span class="valor">{{ $valor }}</span><span class="detalhe">{{ $detalhe }}</span></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    <section class="folha" aria-labelledby="titulo-cadastral-rede">
        <div class="folha-cabecalho"><div><h2 id="titulo-cadastral-rede">Indicadores cadastrais</h2><p>Pendências por pessoa na escola, sem filtro anual; cadastro atual das unidades.</p></div></div>
        <div class="folha-corpo">
            <ul class="painel-rede-cartoes">
                @foreach ($cadastrais as [$rotulo, $valor, $icone, $tom, $url, $detalhe])
                    <li class="painel-rede-cartao tom-{{ $tom }}">
                        <a href="{{ $url }}">
                            <span class="icone"><x-icon :name="$icone" :size="22" /></span>
                            <span class="corpo"><span class="titulo">{{ $rotulo }}</span><span class="valor">{{ $valor }}</span><span class="detalhe">{{ $detalhe }}</span></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </section>

    @if ($rows->isNotEmpty())
        <div class="painel-rede-graficos">
            <section class="folha" aria-labelledby="titulo-grafico-matriculas">
                <div class="folha-cabecalho"><div><h2 id="titulo-grafico-matriculas"><x-icon name="indicadores" :size="18" /> Matrículas ativas por escola</h2><p>Da maior para a menor, no ano consultado.</p></div></div>
                <div class="folha-corpo">
                    <ul class="grafico-barras-h" aria-label="Matrículas ativas por escola">
                        @foreach ($porMatricula as $item)
                            <li>
                                <span class="rotulo">{{ $item['school']->name }}</span>
                                <span class="trilho"><span class="barra tom-petroleo" style="width: {{ round(100 * $item['enrollments'] / $maiorMatricula, 1) }}%"></span></span>
                                <span class="valor">{{ $item['enrollments'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
            <section class="folha" aria-labelledby="titulo-grafico-atencao">
                <div class="folha-cabecalho"><div><h2 id="titulo-grafico-atencao"><x-icon name="alerta" :size="18" /> Alertas de faltas e pendências por escola</h2><p>Compare onde o acompanhamento precisa chegar primeiro.</p></div></div>
                <div class="folha-corpo">
                    <p class="grafico-legenda"><span class="chave tom-vermelho"></span> Alertas de faltas <span class="chave tom-ouro"></span> Cadastros com pendência</p>
                    <ul class="grafico-barras-h duplo" aria-label="Alertas de faltas e cadastros com pendência por escola">
                        @foreach ($rows as $item)
                            <li>
                                <span class="rotulo">{{ $item['school']->name }}</span>
                                <span class="trilhos">
                                    <span class="trilho"><span class="barra tom-vermelho" style="width: {{ round(100 * $item['alerts'] / $maiorAtencao, 1) }}%"></span></span>
                                    <span class="trilho"><span class="barra tom-ouro" style="width: {{ round(100 * $item['pendencies'] / $maiorAtencao, 1) }}%"></span></span>
                                </span>
                                <span class="valor"><span class="sr-only">Alertas: </span>{{ $item['alerts'] }}<br><span class="sr-only">Pendências: </span>{{ $item['pendencies'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>
        </div>
    @endif

    <section class="folha" aria-labelledby="titulo-hoje-rede">
        <div class="folha-cabecalho"><div><h2 id="titulo-hoje-rede">Hoje na escola - resumo da rede</h2><p>Referência de hoje: {{ ($todayReference->year ? $todayReference->year->year.' - ' : '').$todayReference->label() }}. Prioridades atuais, independentes da consulta anual acima. Contagens da equipe em grupos pequenos são protegidas.</p></div></div>
        <div class="folha-corpo">
            <div class="hoje-rede-grade">
                @forelse ($rows as $row)
                    <div class="hoje-rede-unidade {{ $row['today'] === [] ? 'em-dia' : 'com-itens' }}">
                        <h3><a href="{{ route('schools.show', ['municipio' => $slug, 'escola' => $row['school']->id]) }}#hoje-na-escola">{{ $row['school']->name }}</a></h3>
                        @if ($row['today'] === [])
                            <p class="em-dia-texto"><x-icon name="conferir" :size="16" /> Tudo em dia</p>
                        @else
                            <ul class="hoje-lista">
                                @foreach ($row['today'] as $type => $item)
                                    <li><strong>{{ $item['count'] ?? 'Protegido' }}</strong> - <a href="{{ route('schools.show', ['municipio' => $slug, 'escola' => $row['school']->id]) }}#hoje-na-escola-{{ $type }}">{{ \App\Schools\TodayAtSchool::LABELS[$type] }}</a></li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @empty
                    <p>Nenhuma escola ativa.</p>
                @endforelse
            </div>
        </div>
    </section>

    <section class="folha painel-rede-unidades" id="escolas-da-rede" aria-labelledby="titulo-unidades-rede">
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
