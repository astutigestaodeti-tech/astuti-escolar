@extends($imprimir ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Quadro de servidores e lotação')
@section('body-class', 'pagina-relatorio pagina-lotacao')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $slug = $municipality->slug;
    $rota = $school ? 'school.staff.allocation' : 'staff.allocation.network';
    $base = $school ? ['municipio' => $slug, 'escola' => $school->id] : ['municipio' => $slug];
    $consulta = array_filter(['ano' => $year?->id, 'escola' => $filters['escola'] ?? null, 'cargo' => $filters['cargo'] ?? null, 'busca' => $filters['busca'] ?? null]);
    $aplicados = array_filter([
        'Escola' => $school === null && isset($filters['escola']) ? $schools->firstWhere('id', $filters['escola'])?->name : null,
        'Cargo' => isset($filters['cargo']) ? $roles[$filters['cargo']] : null,
        'Busca' => isset($filters['busca']) ? '“'.$filters['busca'].'”' : null,
    ]);
    if ($imprimir) {
        $orientacaoDocumento = 'landscape';
        $voltarDocumento = route($rota, [...$base, ...$consulta]);
        $identificacaoDocumento = array_filter(['Escola' => $school?->name ?? 'Rede municipal', 'Ano letivo' => $year?->year, 'Situação em' => now('America/Sao_Paulo')->format('d/m/Y')]);
    }
    $professores = $staff->where('role', 'teacher');
    $semTurma = $professores->where('quantidade_turmas', 0);
@endphp

@section('trilha')
    @if ($school)
        <a href="{{ route('school.staff.index', ['municipio' => $slug, 'escola' => $school->id]) }}">Servidores</a>
    @else
        <a href="{{ route('network.panel.index', ['municipio' => $slug]) }}">Painel da rede</a>
    @endif
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Quadro e lotação</span>
@endsection

@section('content')
    @unless ($imprimir)
        <div class="folha-titulo">
            <div>
                <span class="contexto">{{ $school?->name ?? 'Rede municipal' }}</span>
                <h1>Quadro de servidores e lotação</h1>
                <p>Servidores ativos por escola e cargo, as turmas de cada professor no ano, as turmas sem professor e os professores sem turma.</p>
            </div>
            <div class="acoes-titulo">
                <a class="botao secundario" href="{{ route($rota, [...$base, ...$consulta, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a>
            </div>
        </div>
        <form class="barra-filtros folha" method="GET" action="{{ route($rota, $base) }}" aria-label="Filtros do quadro de servidores">
            @if ($years->isNotEmpty())
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="lot-ano">Ano letivo</label>
                    <select class="entrada" id="lot-ano" name="ano">
                        @foreach ($years as $opcao)<option value="{{ $opcao->id }}" @selected($year?->id === $opcao->id)>{{ $opcao->year }}</option>@endforeach
                    </select>
                </div>
            @endif
            @unless ($school)
                <div class="barra-filtros-campo largo">
                    <label class="rotulo" for="lot-escola">Escola</label>
                    <select class="entrada" id="lot-escola" name="escola">
                        <option value="">Todas</option>
                        @foreach ($schools as $opcao)<option value="{{ $opcao->id }}" @selected(($filters['escola'] ?? '') === $opcao->id)>{{ $opcao->name }}</option>@endforeach
                    </select>
                </div>
            @endunless
            <div class="barra-filtros-campo">
                <label class="rotulo" for="lot-cargo">Cargo</label>
                <select class="entrada" id="lot-cargo" name="cargo">
                    <option value="">Todos</option>
                    @foreach ($roles as $chave => $rotulo)<option value="{{ $chave }}" @selected(($filters['cargo'] ?? '') === $chave)>{{ $rotulo }}</option>@endforeach
                </select>
            </div>
            <div class="barra-filtros-campo largo">
                <label class="rotulo" for="lot-busca">Servidor</label>
                <input class="entrada" id="lot-busca" type="search" name="busca" value="{{ $filters['busca'] ?? '' }}" maxlength="120" placeholder="Nome (acento não importa)" autocomplete="off">
            </div>
            <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
        </form>
    @endunless

    <div class="relatorio-corpo">
        @if ($imprimir && $aplicados !== [])
            <p class="relatorio-filtros-aplicados">Filtros: {{ collect($aplicados)->map(fn ($valor, $rotulo) => $rotulo.': '.$valor)->implode('; ') }}.</p>
        @endif
        @if ($referenceDate)
            {{-- AU-020: a data da situação fica à vista; ano terminado mostra o último dia. --}}
            <p class="relatorio-filtros-aplicados">Situação das atribuições em {{ $referenceDate->format('d/m/Y') }}{{ $referenceDate->toDateString() !== today()->toDateString() ? ' (data dentro do calendário de '.$year->year.')' : '' }}.</p>
        @endif
        <ul class="relatorio-resumo" aria-label="Resumo">
            <li class="tom-neutro"><span class="valor">{{ $staff->count() }}</span><span>Servidores ativos</span></li>
            <li class="tom-azul"><span class="valor">{{ $professores->count() }}</span><span>Professores</span></li>
            <li class="tom-vermelho"><span class="valor">{{ $classesWithoutTeacher->count() }}</span><span>Turmas sem professor</span></li>
            <li class="tom-ouro"><span class="valor">{{ $semTurma->count() }}</span><span>Professores sem turma</span></li>
        </ul>

        @if ($resumo->count() > 1 || ! $school)
            <section aria-labelledby="titulo-resumo-escolas">
                <h2 id="titulo-resumo-escolas">Servidores por escola e cargo</h2>
                @if ($resumo->isEmpty())
                    <p class="vazio">Nenhum servidor ativo {{ $aplicados !== [] ? 'com estes filtros' : 'cadastrado' }}. Os servidores são cadastrados em cada escola, na tela Servidores.</p>
                @else
                    <div class="rolagem">
                        <table class="tabela relatorio-tabela">
                            <thead><tr><th scope="col">Escola</th>@foreach ($roles as $rotulo)<th scope="col" class="numero">{{ $rotulo }}</th>@endforeach<th scope="col" class="numero">Total</th></tr></thead>
                            <tbody>
                                @foreach ($resumo as $escola => $contagem)
                                    <tr><th scope="row">{{ $escola }}</th>@foreach ($roles as $chave => $rotulo)<td class="numero">{{ $contagem[$chave] ?? 0 }}</td>@endforeach<td class="numero"><strong>{{ $contagem['total'] }}</strong></td></tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr><th scope="row">Total</th>@foreach ($roles as $chave => $rotulo)<td class="numero">{{ $resumo->sum(fn ($c) => $c[$chave] ?? 0) }}</td>@endforeach<td class="numero">{{ $staff->count() }}</td></tr></tfoot>
                        </table>
                    </div>
                @endif
            </section>
        @endif

        <section aria-labelledby="titulo-sem-professor">
            <h2 id="titulo-sem-professor">Turmas sem professor{{ $year ? ' em '.$year->year : '' }}</h2>
            @if ($year === null)
                <p class="vazio">Nenhum ano letivo cadastrado.</p>
            @elseif ($classesWithoutTeacher->isEmpty())
                <p class="vazio">Todas as turmas têm professor atribuído.</p>
            @else
                <div class="rolagem">
                    <table class="tabela relatorio-tabela">
                        <thead><tr><th scope="col" class="numero">Nº</th>@unless ($school)<th scope="col">Escola</th>@endunless<th scope="col">Turma</th><th scope="col">Etapa</th><th scope="col">Turno</th></tr></thead>
                        <tbody>
                            @foreach ($classesWithoutTeacher as $turma)
                                <tr><td class="numero">{{ $loop->iteration }}</td>@unless ($school)<td>{{ $turma->escola }}</td>@endunless<th scope="row">{{ $turma->turma }}</th><td>{{ $turma->etapa }}</td><td>{{ $turma->turno ?: '-' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p>Atribua o professor na tela da turma, em Professores da turma.</p>
            @endif
        </section>

        @if ($classesEnded->isNotEmpty())
            <section aria-labelledby="titulo-atribuicao-encerrada">
                <h2 id="titulo-atribuicao-encerrada">Turmas com atribuição encerrada{{ $year ? ' em '.$year->year : '' }}</h2>
                <p>Estas turmas tiveram professor no ano, e a atribuição terminou antes de {{ $referenceDate->format('d/m/Y') }}.</p>
                <div class="rolagem">
                    <table class="tabela relatorio-tabela">
                        <thead><tr><th scope="col" class="numero">Nº</th>@unless ($school)<th scope="col">Escola</th>@endunless<th scope="col">Turma</th><th scope="col">Etapa</th><th scope="col">Turno</th></tr></thead>
                        <tbody>
                            @foreach ($classesEnded as $turma)
                                <tr><td class="numero">{{ $loop->iteration }}</td>@unless ($school)<td>{{ $turma->escola }}</td>@endunless<th scope="row">{{ $turma->turma }}</th><td>{{ $turma->etapa }}</td><td>{{ $turma->turno ?: '-' }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p>Total: {{ $classesEnded->count() }}.</p>
            </section>
        @endif

        <section aria-labelledby="titulo-lotacao">
            <h2 id="titulo-lotacao">Lotação dos servidores</h2>
            @if ($staff->isEmpty())
                <p class="vazio">Nenhum servidor ativo {{ $aplicados !== [] ? 'com estes filtros' : 'cadastrado' }}.</p>
            @else
                <div class="rolagem">
                    <table class="tabela relatorio-tabela">
                        <thead><tr><th scope="col" class="numero">Nº</th>@unless ($school)<th scope="col">Escola</th>@endunless<th scope="col">Servidor</th><th scope="col">Matrícula</th><th scope="col">Cargo</th><th scope="col">Vínculo</th><th scope="col">Turmas no ano</th></tr></thead>
                        <tbody>
                            @foreach ($staff as $membro)
                                <tr>
                                    <td class="numero">{{ $loop->iteration }}</td>
                                    @unless ($school)<td>{{ $membro->escola }}</td>@endunless
                                    <th scope="row">{{ $membro->full_name }}</th>
                                    <td>{{ $membro->registration_number ?? '-' }}</td>
                                    <td>{{ $roles[$membro->role] ?? $membro->role }}</td>
                                    <td>{{ $membro->vinculo ?? '-' }}</td>
                                    <td>
                                        @if ($membro->role === 'teacher' && $membro->quantidade_turmas === 0)
                                            <span class="selo alerta">Sem turma</span>
                                        @else
                                            {{ $membro->turmas === [] ? '-' : implode('; ', $membro->turmas) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="lista-impressa-total"><strong>Total: {{ $staff->count() }} {{ $staff->count() === 1 ? 'servidor' : 'servidores' }}.</strong></p>
            @endif
        </section>
    </div>
@endsection
