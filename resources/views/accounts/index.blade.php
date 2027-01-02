@extends('layouts.municipal')

@section('title', 'Usuários e permissões')

@section('trilha')
    <span aria-current="page">Usuários e permissões</span>
@endsection

@php
    $base = ['municipio' => $municipality->slug];
    $nomesEscolas = $todasEscolas->pluck('name', 'id');
@endphp

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Secretaria de Educação</span>
            <h1>Usuários e permissões</h1>
            <p>{{ $autoridade['rede'] ? 'Contas da Prefeitura, os papéis de cada pessoa e as escolas que ela enxerga.' : 'Contas de secretaria, coordenação e professores das escolas que você dirige.' }}</p>
        </div>
        <div class="acoes-titulo">
            <x-imprimir-lista />
            <a class="botao primario" href="{{ route('accounts.create', $base) }}">Nova conta</a>
        </div>
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif

    <section class="folha" aria-labelledby="titulo-contas">
        <div class="folha-cabecalho"><div><h2 id="titulo-contas">Contas</h2><p>Busca por nome ou e-mail, sem diferença entre letras com e sem acento.</p></div></div>
        <form class="busca filtros-lista" method="GET" action="{{ route('accounts.index', $base) }}" role="search" data-pesquisa-viva="resultados-contas">
            <div class="campo">
                <x-icon name="busca" :size="18" />
                <label class="sr-only" for="busca">Nome ou e-mail</label>
                <input id="busca" type="search" name="busca" value="{{ $filtros['busca'] ?? '' }}" maxlength="120" placeholder="Nome ou e-mail (acento não importa)" autocomplete="off">
            </div>
            <label class="sr-only" for="filtro-papel">Papel</label>
            <select id="filtro-papel" name="papel" class="entrada" data-lista-acompanha>
                <option value="">Todos os papéis</option>
                @foreach ($papeis as $chave => $definicao)
                    <option value="{{ $chave }}" @selected(($filtros['papel'] ?? '') === $chave)>{{ $definicao[0] }}</option>
                @endforeach
            </select>
            <label class="sr-only" for="filtro-escola">Escola</label>
            <select id="filtro-escola" name="escola" class="entrada" data-lista-acompanha>
                <option value="">Todas as escolas</option>
                @foreach ($escolas as $escola)
                    <option value="{{ $escola->id }}" @selected(($filtros['escola'] ?? '') === $escola->id)>{{ $escola->name }}</option>
                @endforeach
            </select>
            <label class="sr-only" for="filtro-situacao">Situação</label>
            <select id="filtro-situacao" name="situacao" class="entrada" data-lista-acompanha>
                <option value="">Ativas e inativas</option>
                <option value="ativos" @selected(($filtros['situacao'] ?? '') === 'ativos')>Com papel ativo</option>
                <option value="inativos" @selected(($filtros['situacao'] ?? '') === 'inativos')>Sem papel ativo</option>
            </select>
            <button class="botao" type="submit" data-botao-filtrar><x-icon name="busca" :size="16" /> Pesquisar</button>
        </form>
        <div id="resultados-contas" data-lista-resultados data-resumo="{{ $contas->count() }} {{ $contas->count() === 1 ? 'conta encontrada' : 'contas encontradas' }}.">
        @if ($contas->isEmpty())
            <div class="vazio">Nenhuma conta com estes filtros.</div>
        @else
            <div class="rolagem">
                <table class="tabela lista-numerada">
                    <thead><tr><th scope="col">Nome</th><th scope="col">E-mail</th><th scope="col">Papéis e escolas</th>@if (\App\Security\SegundoFator::exigido())<th scope="col">Segundo fator</th>@endif<th scope="col" class="so-tela">Ações</th></tr></thead>
                    <tbody>
                        @foreach ($contas as $linha)
                            <tr>
                                <td><strong>{{ $linha->user->name }}</strong></td>
                                <td>{{ $linha->user->email }}</td>
                                <td>
                                    @foreach ($linha->papeis as $papel)
                                        <div>{{ $papel['rotulo'] }}@unless ($papel['ativo']) <span class="texto-suave">(inativo)</span>@endunless
                                            @if ($papel['escolas'] !== [])<span class="texto-suave">: {{ collect($papel['escolas'])->map(fn ($id) => $nomesEscolas[$id] ?? 'escola inativa')->sort()->implode(', ') }}</span>@endif
                                        </div>
                                    @endforeach
                                </td>
                                @if (\App\Security\SegundoFator::exigido())<td>{{ $linha->user->two_factor_confirmed_at ? 'Ativado' : 'Não ativado' }}</td>@endif
                                <td class="so-tela"><a href="{{ route('accounts.edit', [...$base, 'usuario' => $linha->user->id]) }}">Abrir</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <x-lista-impressa-total :total="$contas->count()" singular="conta" plural="contas" :filtros="['Busca' => ($filtros['busca'] ?? '') !== '' ? '“'.$filtros['busca'].'”' : null, 'Papel' => isset($filtros['papel']) ? $papeis[$filtros['papel']][0] : null, 'Escola' => isset($filtros['escola']) ? ($nomesEscolas[$filtros['escola']] ?? null) : null]" />
            </div>
        @endif
        </div>
    </section>
@endsection
