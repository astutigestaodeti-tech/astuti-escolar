@extends($imprimir ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Movimentação de alunos')
@section('body-class', 'pagina-relatorio pagina-movimentacao')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $slug = $municipality->slug;
    $rota = $school ? 'school.movements.index' : 'movements.network';
    $base = $school ? ['municipio' => $slug, 'escola' => $school->id] : ['municipio' => $slug];
    $consulta = array_filter(['ano' => $year?->id, 'de' => $filters['de'] ?? null, 'ate' => $filters['ate'] ?? null,
        'escola' => $filters['escola'] ?? null, 'tipo' => $filters['tipo'] ?? null, 'busca' => $filters['busca'] ?? null]);
    $data = fn (?string $d): string => \App\Http\Controllers\StudentMovementReportController::formatDate($d);
    $aplicados = array_filter([
        'Escola' => $school === null && isset($filters['escola']) ? $schools->firstWhere('id', $filters['escola'])?->name : null,
        'Movimento' => isset($filters['tipo']) ? $types[$filters['tipo']] : null,
        'Busca' => isset($filters['busca']) ? '“'.$filters['busca'].'”' : null,
    ]);
    if ($imprimir) {
        $orientacaoDocumento = $school ? 'portrait' : 'landscape';
        $voltarDocumento = route($rota, [...$base, ...$consulta]);
        $identificacaoDocumento = array_filter(['Escola' => $school?->name ?? 'Rede municipal', 'Ano letivo' => $year?->year, 'Período' => $data($from).' a '.$data($to)]);
    }
    $porTipo = $rows->countBy('tipo');
    $entradas = ($porTipo['nova'] ?? 0) + ($porTipo['recebida'] ?? 0);
    $saidas = $rows->count() - $entradas - ($porTipo['conclusao'] ?? 0);
    $cores = ['nova' => 'tom-verde', 'recebida' => 'tom-verde', 'expedida' => 'tom-azul', 'saiu' => 'tom-ouro', 'abandono' => 'tom-vermelho', 'obito' => 'tom-neutro', 'conclusao' => 'tom-azul'];
@endphp

@section('trilha')
    @if ($school)
        <a href="{{ route('schools.show', ['municipio' => $slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    @else
        <a href="{{ route('network.panel.index', ['municipio' => $slug]) }}">Painel da rede</a>
    @endif
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Movimentação de alunos</span>
@endsection

@section('content')
    @unless ($imprimir)
        <div class="folha-titulo">
            <div>
                <span class="contexto">{{ $school?->name ?? 'Rede municipal' }}</span>
                <h1>Movimentação de alunos</h1>
                <p>Entradas, transferências, abandono e conclusão no período, para o fechamento do mês e a situação do aluno no Censo Escolar.</p>
            </div>
            @if ($year !== null)
                <div class="acoes-titulo">
                    <a class="botao secundario" href="{{ route($rota, [...$base, ...$consulta, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a>
                </div>
            @endif
        </div>
        @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
        @if ($years->isNotEmpty())
            <form class="barra-filtros folha" method="GET" action="{{ route($rota, $base) }}" aria-label="Filtros da movimentação">
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="mov-ano">Ano letivo</label>
                    <select class="entrada" id="mov-ano" name="ano">
                        @foreach ($years as $opcao)<option value="{{ $opcao->id }}" @selected($year?->id === $opcao->id)>{{ $opcao->year }}</option>@endforeach
                    </select>
                </div>
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="mov-de">De</label>
                    <input class="entrada" id="mov-de" type="date" name="de" value="{{ $from }}">
                </div>
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="mov-ate">Até</label>
                    <input class="entrada" id="mov-ate" type="date" name="ate" value="{{ $to }}">
                </div>
                @unless ($school)
                    <div class="barra-filtros-campo largo">
                        <label class="rotulo" for="mov-escola">Escola</label>
                        <select class="entrada" id="mov-escola" name="escola">
                            <option value="">Todas</option>
                            @foreach ($schools as $opcao)<option value="{{ $opcao->id }}" @selected(($filters['escola'] ?? '') === $opcao->id)>{{ $opcao->name }}</option>@endforeach
                        </select>
                    </div>
                @endunless
                <div class="barra-filtros-campo largo">
                    <label class="rotulo" for="mov-tipo">Movimento</label>
                    <select class="entrada" id="mov-tipo" name="tipo">
                        <option value="">Todos</option>
                        @foreach ($types as $chave => $rotulo)<option value="{{ $chave }}" @selected(($filters['tipo'] ?? '') === $chave)>{{ $rotulo }}</option>@endforeach
                    </select>
                </div>
                <div class="barra-filtros-campo largo">
                    <label class="rotulo" for="mov-busca">Aluno</label>
                    <input class="entrada" id="mov-busca" type="search" name="busca" value="{{ $filters['busca'] ?? '' }}" maxlength="120" placeholder="Nome (acento não importa)" autocomplete="off">
                </div>
                <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
            </form>
        @endif
    @endunless

    <div class="relatorio-corpo">
        @if ($year === null)
            <p class="vazio">Nenhum ano letivo cadastrado. Cadastre o ano em Secretaria da rede, Anos letivos.</p>
        @else
            @if ($imprimir && $aplicados !== [])
                <p class="relatorio-filtros-aplicados">Filtros: {{ collect($aplicados)->map(fn ($valor, $rotulo) => $rotulo.': '.$valor)->implode('; ') }}.</p>
            @endif
            <ul class="relatorio-resumo" aria-label="Resumo do período">
                <li class="tom-verde"><span class="valor">{{ $entradas }}</span><span>Entradas</span></li>
                <li class="tom-vermelho"><span class="valor">{{ $saidas }}</span><span>Saídas</span></li>
                <li class="tom-neutro"><span class="valor">{{ $entradas - $saidas >= 0 ? '+' : '' }}{{ $entradas - $saidas }}</span><span>Saldo do período</span></li>
                <li class="tom-ouro"><span class="valor">{{ $porTipo['abandono'] ?? 0 }}</span><span>Abandonos</span></li>
                <li class="tom-azul"><span class="valor">{{ $porTipo['conclusao'] ?? 0 }}</span><span>Conclusões</span></li>
            </ul>

            <section aria-labelledby="titulo-por-tipo">
                <h2 id="titulo-por-tipo">Por tipo de movimento</h2>
                <div class="rolagem">
                    <table class="tabela relatorio-tabela">
                        <thead><tr><th scope="col">Movimento</th><th scope="col" class="numero">Alunos</th></tr></thead>
                        <tbody>
                            @foreach ($types as $chave => $rotulo)
                                <tr><th scope="row">{{ $rotulo }}</th><td class="numero">{{ $porTipo[$chave] ?? 0 }}</td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><th scope="row">Total de movimentos</th><td class="numero">{{ $rows->count() }}</td></tr></tfoot>
                    </table>
                </div>
            </section>

            <section aria-labelledby="titulo-lista">
                <h2 id="titulo-lista">Alunos movimentados de {{ $data($from) }} a {{ $data($to) }}</h2>
                @if ($rows->isEmpty())
                    <p class="vazio">Nenhuma movimentação {{ $aplicados !== [] ? 'com estes filtros' : 'neste período' }}. As transferências e saídas são registradas na ficha do aluno, em Matrículas.</p>
                @else
                    <div class="rolagem">
                        <table class="tabela relatorio-tabela">
                            <thead><tr>
                                <th scope="col" class="numero">Nº</th><th scope="col">Data</th><th scope="col">Aluno</th>
                                @unless ($school)<th scope="col">Escola</th>@endunless
                                <th scope="col">Turma</th><th scope="col">Movimento</th><th scope="col">Origem ou destino</th>
                            </tr></thead>
                            <tbody>
                                @foreach ($rows as $linha)
                                    <tr>
                                        <td class="numero">{{ $loop->iteration }}</td>
                                        <td class="numero">{{ $data($linha['data']) }}</td>
                                        <th scope="row">{{ $linha['aluno'] }}</th>
                                        @unless ($school)<td>{{ $linha['escola'] }}</td>@endunless
                                        <td>{{ $linha['turma'] ?? '-' }}</td>
                                        <td><span @class(['selo', 'alerta' => in_array($linha['tipo'], ['abandono', 'saiu'], true), 'neutro' => in_array($linha['tipo'], ['obito', 'conclusao', 'expedida'], true)])>{{ $types[$linha['tipo']] }}</span></td>
                                        <td>{{ $linha['detalhe'] ?? '-' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="lista-impressa-total"><strong>Total: {{ $rows->count() }} {{ $rows->count() === 1 ? 'movimento' : 'movimentos' }}.</strong></p>
                @endif
            </section>
        @endif
    </div>
@endsection
