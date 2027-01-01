@extends($imprimir ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Mapa de vagas')
@section('body-class', 'pagina-relatorio pagina-mapa-vagas')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $slug = $municipality->slug;
    $consulta = array_filter(['ano' => $year?->id, 'escola' => $filters['escola'] ?? null, 'etapa' => $filters['etapa'] ?? null,
        'turno' => $filters['turno'] ?? null, 'situacao' => $filters['situacao'] ?? null]);
    $situacoes = ['com_vaga' => 'Com vaga livre', 'lotadas' => 'Lotadas', 'sem_capacidade' => 'Sem capacidade cadastrada'];
    $aplicados = array_filter([
        'Escola' => isset($filters['escola']) ? $schools->firstWhere('id', $filters['escola'])?->name : null,
        'Etapa' => $filters['etapa'] ?? null,
        'Turno' => $filters['turno'] ?? null,
        'Situação' => isset($filters['situacao']) ? $situacoes[$filters['situacao']] : null,
    ]);
    if ($imprimir) {
        $orientacaoDocumento = 'portrait';
        $voltarDocumento = route('reports.vacancies', ['municipio' => $slug, ...$consulta]);
        $identificacaoDocumento = ['Ano letivo' => $year?->year, ...$aplicados, 'Situação em' => now('America/Sao_Paulo')->format('d/m/Y')];
    }
    $comCapacidade = $classes->whereNotNull('capacidade');
    $totalCapacidade = (int) $comCapacidade->sum('capacidade');
    $totalMatriculados = (int) $classes->sum('matriculados');
    $totalLivres = (int) $comCapacidade->sum(fn ($t) => max(0, $t->livres));
    $lotadas = $comCapacidade->filter(fn ($t) => $t->livres <= 0)->count();
    $semCapacidade = $classes->whereNull('capacidade')->count();
    $totalAguardando = (int) $cruzamento->sum('aguardando');
    $numero = fn (int $n): string => number_format($n, 0, ',', '.');
@endphp

@section('trilha')
    <a href="{{ route('network.panel.index', ['municipio' => $slug]) }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Mapa de vagas</span>
@endsection

@section('content')
    @unless ($imprimir)
        <div class="folha-titulo">
            <div>
                <span class="contexto">Secretaria da rede</span>
                <h1>Mapa de vagas</h1>
                <p>Vagas de cada turma por escola, etapa e turno, ao lado das crianças que esperam na lista de espera.</p>
            </div>
            @if ($year !== null)
                <div class="acoes-titulo">
                    <a class="botao secundario" href="{{ route('reports.vacancies', ['municipio' => $slug, ...$consulta, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a>
                </div>
            @endif
        </div>
        @if ($years->isNotEmpty())
            <form class="barra-filtros folha" method="GET" action="{{ route('reports.vacancies', ['municipio' => $slug]) }}" aria-label="Filtros do mapa de vagas">
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="vagas-ano">Ano letivo</label>
                    <select class="entrada" id="vagas-ano" name="ano">
                        @foreach ($years as $opcao)<option value="{{ $opcao->id }}" @selected($year?->id === $opcao->id)>{{ $opcao->year }}</option>@endforeach
                    </select>
                </div>
                <div class="barra-filtros-campo largo">
                    <label class="rotulo" for="vagas-escola">Escola</label>
                    <select class="entrada" id="vagas-escola" name="escola">
                        <option value="">Todas</option>
                        @foreach ($schools as $school)<option value="{{ $school->id }}" @selected(($filters['escola'] ?? '') === $school->id)>{{ $school->name }}</option>@endforeach
                    </select>
                </div>
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="vagas-etapa">Etapa</label>
                    <select class="entrada" id="vagas-etapa" name="etapa">
                        <option value="">Todas</option>
                        @foreach ($stages as $etapa)<option value="{{ $etapa }}" @selected(($filters['etapa'] ?? '') === $etapa)>{{ $etapa }}</option>@endforeach
                    </select>
                </div>
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="vagas-turno">Turno</label>
                    <select class="entrada" id="vagas-turno" name="turno">
                        <option value="">Todos</option>
                        @foreach ($shifts as $turno)<option value="{{ $turno }}" @selected(($filters['turno'] ?? '') === $turno)>{{ $turno }}</option>@endforeach
                    </select>
                </div>
                <div class="barra-filtros-campo">
                    <label class="rotulo" for="vagas-situacao">Situação</label>
                    <select class="entrada" id="vagas-situacao" name="situacao">
                        <option value="">Todas</option>
                        @foreach ($situacoes as $chave => $rotulo)<option value="{{ $chave }}" @selected(($filters['situacao'] ?? '') === $chave)>{{ $rotulo }}</option>@endforeach
                    </select>
                </div>
                <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
            </form>
        @endif
    @endunless

    <div class="relatorio-corpo">
        @if ($year === null)
            <p class="vazio">Nenhum ano letivo cadastrado. Cadastre o ano em Secretaria da rede, Anos letivos, e as turmas em cada escola.</p>
        @else
            @if ($imprimir && $aplicados !== [])
                <p class="relatorio-filtros-aplicados">Filtros: {{ collect($aplicados)->map(fn ($valor, $rotulo) => $rotulo.': '.$valor)->implode('; ') }}.</p>
            @endif
            <ul class="relatorio-resumo" aria-label="Resumo">
                <li class="tom-neutro"><span class="valor">{{ $numero($classes->count()) }}</span><span>Turmas</span></li>
                <li class="tom-azul"><span class="valor">{{ $numero($totalCapacidade) }}</span><span>Vagas cadastradas</span></li>
                <li class="tom-azul"><span class="valor">{{ $numero($totalMatriculados) }}</span><span>Alunos matriculados</span></li>
                <li class="tom-verde"><span class="valor">{{ $numero($totalLivres) }}</span><span>Vagas livres</span></li>
                <li class="tom-vermelho"><span class="valor">{{ $numero($lotadas) }}</span><span>Turmas lotadas</span></li>
                <li class="tom-ouro"><span class="valor">{{ $numero($totalAguardando) }}</span><span>Na lista de espera</span></li>
            </ul>

            @if ($cruzamento->isNotEmpty())
                <section aria-labelledby="titulo-cruzamento">
                    <h2 id="titulo-cruzamento">Lista de espera e vagas livres</h2>
                    <p>Crianças aguardando, contadas pela escola de 1ª opção, e as vagas livres da mesma escola e etapa. Onde há vaga, já dá para convocar.</p>
                    <div class="rolagem">
                        <table class="tabela relatorio-tabela">
                            <thead><tr><th scope="col">Escola</th><th scope="col">Etapa</th><th scope="col" class="numero">Aguardando</th><th scope="col" class="numero">Vagas livres</th><th scope="col">O que fazer</th></tr></thead>
                            <tbody>
                                @foreach ($cruzamento as $linha)
                                    <tr>
                                        <th scope="row">{{ $linha->escola }}</th>
                                        <td>{{ $waitlistStages[$linha->etapa] ?? $linha->etapa }}</td>
                                        <td class="numero">{{ $numero($linha->aguardando) }}</td>
                                        <td class="numero">{{ $linha->turmas === 0 ? '-' : $numero($linha->livres) }}</td>
                                        <td>
                                            @if ($linha->turmas === 0)
                                                <span class="selo neutro">Sem turma desta etapa</span>
                                            @elseif ($linha->pode_chamar > 0)
                                                <span class="selo">Convocar {{ $linha->pode_chamar }}</span>
                                            @else
                                                <span class="selo alerta">Sem vaga</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot><tr><th scope="row" colspan="2">Total</th><td class="numero">{{ $numero($totalAguardando) }}</td><td class="numero">{{ $numero((int) $cruzamento->sum('livres')) }}</td><td>Convocar {{ $numero((int) $cruzamento->sum('pode_chamar')) }}</td></tr></tfoot>
                        </table>
                    </div>
                </section>
            @endif

            <section aria-labelledby="titulo-turmas">
                <h2 id="titulo-turmas">Vagas por turma</h2>
                @if ($classes->isEmpty())
                    <p class="vazio">Nenhuma turma {{ $aplicados !== [] ? 'com estes filtros' : 'cadastrada em '.$year->year }}. As turmas são cadastradas em cada escola, na tela Turmas.</p>
                @else
                    @if ($semCapacidade > 0)
                        <p>{{ $semCapacidade }} {{ $semCapacidade === 1 ? 'turma está' : 'turmas estão' }} sem o número de vagas cadastrado e não {{ $semCapacidade === 1 ? 'entra' : 'entram' }} na conta de vagas livres. Informe as vagas na tela da turma.</p>
                    @endif
                    @foreach ($porEscola as $escola => $turmas)
                        @php
                            $capEscola = (int) $turmas->whereNotNull('capacidade')->sum('capacidade');
                            $livresEscola = (int) $turmas->whereNotNull('capacidade')->sum(fn ($t) => max(0, $t->livres));
                        @endphp
                        <h3>{{ $escola }}</h3>
                        <div class="rolagem">
                            <table class="tabela relatorio-tabela">
                                <thead><tr><th scope="col">Turma</th><th scope="col">Etapa</th><th scope="col">Turno</th><th scope="col" class="numero">Vagas</th><th scope="col" class="numero">Matriculados</th><th scope="col" class="numero">Livres</th><th scope="col" class="numero">Ocupação</th></tr></thead>
                                <tbody>
                                    @foreach ($turmas as $turma)
                                        <tr @class(['lotada' => $turma->livres !== null && $turma->livres <= 0])>
                                            <th scope="row">{{ $turma->turma }}</th>
                                            <td>{{ $turma->etapa }}</td>
                                            <td>{{ $turma->turno ?: '-' }}</td>
                                            <td class="numero">{{ $turma->capacidade ?? 'Não informada' }}</td>
                                            <td class="numero">{{ $turma->matriculados }}</td>
                                            <td class="numero">{{ $turma->livres === null ? '-' : ($turma->livres < 0 ? ($turma->livres * -1).' acima' : $turma->livres) }}</td>
                                            <td class="numero">{{ $turma->ocupacao === null ? '-' : $turma->ocupacao.'%' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot><tr><th scope="row" colspan="3">{{ $turmas->count() }} {{ $turmas->count() === 1 ? 'turma' : 'turmas' }}</th><td class="numero">{{ $numero($capEscola) }}</td><td class="numero">{{ $numero((int) $turmas->sum('matriculados')) }}</td><td class="numero">{{ $numero($livresEscola) }}</td><td class="numero">{{ $capEscola > 0 ? round(100 * $turmas->whereNotNull('capacidade')->sum('matriculados') / $capEscola).'%' : '-' }}</td></tr></tfoot>
                            </table>
                        </div>
                    @endforeach
                    <p class="lista-impressa-total"><strong>Total da rede: {{ $numero($classes->count()) }} {{ $classes->count() === 1 ? 'turma' : 'turmas' }}, {{ $numero($totalMatriculados) }} alunos matriculados e {{ $numero($totalLivres) }} vagas livres.</strong></p>
                @endif
            </section>
        @endif
    </div>
@endsection
