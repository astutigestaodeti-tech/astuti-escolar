@extends($imprimir ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Consulta da auditoria')
@section('body-class', 'pagina-relatorio pagina-auditoria')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $base = ['municipio' => $municipality->slug];
    $consulta = array_filter(['origem' => $filtros['origem'], 'de' => $filtros['de'], 'ate' => $filtros['ate'], 'usuario' => $filtros['usuario'] ?? null, 'modulo' => $filtros['modulo'] ?? null, 'busca' => $filtros['busca'] ?? null]);
    $aplicados = array_filter([
        'Registros' => $filtros['origem'] === 'prefeitura' ? 'Da Prefeitura' : 'Entradas e contas',
        'Período' => \Illuminate\Support\Carbon::parse($filtros['de'])->format('d/m/Y').' a '.\Illuminate\Support\Carbon::parse($filtros['ate'])->format('d/m/Y'),
        'Usuário' => isset($filtros['usuario']) ? $usuarios->firstWhere('id', $filtros['usuario'])?->name : null,
        'Módulo' => isset($filtros['modulo']) ? ($modulos[$filtros['modulo']] ?? null) : null,
        'Busca' => ($filtros['busca'] ?? '') !== '' ? '“'.$filtros['busca'].'”' : null,
    ]);
    if ($imprimir) {
        $orientacaoDocumento = 'landscape';
        $voltarDocumento = route('audit.index', [...$base, ...$consulta]);
        $identificacaoDocumento = $aplicados;
    }
@endphp

@section('trilha')
    <a href="{{ route('network.panel.index', $base) }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Consulta da auditoria</span>
@endsection

@section('content')
    @unless ($imprimir)
        <div class="folha-titulo">
            <div>
                <span class="contexto">Secretaria de Educação</span>
                <h1>Consulta da auditoria</h1>
                <p>Quem fez o quê, quando e de onde. Os registros não podem ser alterados nem apagados.</p>
            </div>
            <div class="acoes-titulo">
                <a class="botao secundario" href="{{ route('audit.index', [...$base, ...$consulta, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a>
                <a class="botao secundario" href="{{ route('audit.export', [...$base, ...$consulta]) }}">Exportar planilha</a>
            </div>
        </div>
        <form class="barra-filtros folha" method="GET" action="{{ route('audit.index', $base) }}" aria-label="Filtros da auditoria">
            <div class="barra-filtros-campo">
                <label class="rotulo" for="aud-origem">Registros</label>
                <select class="entrada" id="aud-origem" name="origem">
                    <option value="prefeitura" @selected($filtros['origem'] === 'prefeitura')>Da Prefeitura (escolas e rede)</option>
                    <option value="acesso" @selected($filtros['origem'] === 'acesso')>Entradas e contas</option>
                </select>
            </div>
            <div class="barra-filtros-campo">
                <label class="rotulo" for="aud-de">De</label>
                <input class="entrada" id="aud-de" type="date" name="de" value="{{ $filtros['de'] }}">
            </div>
            <div class="barra-filtros-campo">
                <label class="rotulo" for="aud-ate">Até</label>
                <input class="entrada" id="aud-ate" type="date" name="ate" value="{{ $filtros['ate'] }}">
            </div>
            <div class="barra-filtros-campo largo">
                <label class="rotulo" for="aud-usuario">Usuário</label>
                <select class="entrada" id="aud-usuario" name="usuario">
                    <option value="">Todos</option>
                    @foreach ($usuarios as $u)<option value="{{ $u->id }}" @selected(($filtros['usuario'] ?? '') === $u->id)>{{ $u->name }}</option>@endforeach
                </select>
            </div>
            <div class="barra-filtros-campo">
                <label class="rotulo" for="aud-modulo">Módulo</label>
                <select class="entrada" id="aud-modulo" name="modulo">
                    <option value="">Todos</option>
                    @foreach ($modulos as $chave => $rotulo)<option value="{{ $chave }}" @selected(($filtros['modulo'] ?? '') === $chave)>{{ $rotulo }}</option>@endforeach
                </select>
            </div>
            <div class="barra-filtros-campo largo">
                <label class="rotulo" for="aud-busca">Texto</label>
                <input class="entrada" id="aud-busca" type="search" name="busca" value="{{ $filtros['busca'] ?? '' }}" maxlength="120" placeholder="Ex.: boletim, matrícula (acento não importa)" autocomplete="off">
            </div>
            <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
        </form>
    @endunless

    <div class="relatorio-corpo">
        @if ($imprimir)
            <p class="relatorio-filtros-aplicados">Filtros: {{ collect($aplicados)->map(fn ($valor, $rotulo) => $rotulo.': '.$valor)->implode('; ') }}.</p>
        @endif
        @if ($linhas->isEmpty())
            <p class="vazio">Nenhum registro com estes filtros.</p>
        @else
            <div class="rolagem">
                <table class="tabela relatorio-tabela">
                    <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Data e hora</th><th scope="col">Usuário</th><th scope="col">O que foi feito</th><th scope="col">Registro</th><th scope="col">IP</th></tr></thead>
                    <tbody>
                        @foreach ($linhas as $linha)
                            <tr>
                                <td class="numero">{{ ($pagina ? ($pagina->currentPage() - 1) * $pagina->perPage() : 0) + $loop->iteration }}</td>
                                <td>{{ $linha->quando }}</td>
                                <td>{{ $linha->usuario }}@if ($linha->papel)<br><small class="texto-suave">{{ $linha->papel }}</small>@endif</td>
                                <td>
                                    {{ $linha->frase }}
                                    @if ($linha->campos !== [])
                                        @if ($imprimir)
                                            <br><small>{{ collect($linha->campos)->map(fn ($c) => $c['campo'].': '.$c['antes'].' → '.$c['depois'])->implode('; ') }}</small>
                                        @else
                                            <details><summary>O que mudou ({{ count($linha->campos) }})</summary>
                                                <ul>@foreach ($linha->campos as $campo)<li><strong>{{ $campo['campo'] }}</strong>: {{ $campo['antes'] }} → {{ $campo['depois'] }}</li>@endforeach</ul>
                                            </details>
                                        @endif
                                    @endif
                                </td>
                                <td>{{ $linha->registro ?: '-' }}</td>
                                <td>{{ $linha->ip ?: '-' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p>Total: {{ $total }} {{ $total === 1 ? 'registro' : 'registros' }}.@if ($imprimir && $total > $linhas->count()) A impressão traz os {{ $linhas->count() }} mais recentes; refine os filtros ou exporte a planilha para ver todos.@endif</p>
            @if ($pagina && $pagina->hasPages())
                {{ $pagina->links('pagination.astuti', ['rotulo' => 'Páginas da auditoria']) }}
            @endif
        @endif
    </div>
@endsection
