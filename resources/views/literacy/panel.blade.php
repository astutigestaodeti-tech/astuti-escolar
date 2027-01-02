@extends('layouts.municipal')

@section('title', $school ? 'Alfabetização da escola' : 'Alfabetização da rede')
@section('body-class', 'pagina-alfabetizacao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/alfabetizacao.css') }}?v={{ filemtime(public_path('css/alfabetizacao.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug];
    $schoolParams = $school ? [...$params, 'escola' => $school->id] : $params;
    $routeName = $school ? 'school.literacy.panel' : 'literacy.network';
@endphp

@section('content')
    <div class="folha-titulo"><div><span class="contexto">{{ $school?->name ?? 'Secretaria Municipal de Educação' }}</span><h1>{{ $school ? 'Alfabetização da escola' : 'Alfabetização da rede' }}</h1><p>Acompanhamento pedagógico do 1º e 2º ano do Ensino Fundamental.</p></div></div>
    @if ($school ? \Illuminate\Support\Facades\Gate::allows('manageStudents', [$school, $municipality]) : \Illuminate\Support\Facades\Gate::allows('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality]))
        <nav class="folha" aria-label="Consultas de alfabetização">
            <div class="folha-corpo">
                <a class="botao secundario" href="{{ route($school ? 'school.literacy.indicators' : 'literacy.indicators', [...$schoolParams, ...($year ? ['ano' => $year->id] : [])]) }}">Indicadores de alfabetização</a>
                @if (! $school && \Illuminate\Support\Facades\Gate::allows('publishLiteracyRubric', [\App\Models\Tenant\School::class, $municipality]))
                    <div class="acoes-linha">
                        <a class="botao secundario" href="{{ route('literacy.rubrics.index', $params) }}">Gestão de rubricas de alfabetização</a>
                    </div>
                @endif
            </div>
        </nav>
    @endif
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Período de acompanhamento</h2><p>Sondagem interna da rede, em quatro bimestres.</p></div></div>
        <div class="folha-corpo">
            @if ($years->isNotEmpty())
                <form method="GET" action="{{ route($routeName, $schoolParams) }}" class="alfabetizacao-form">
                    <label>Ano letivo <select class="entrada" name="ano">@foreach ($years as $option)<option value="{{ $option->id }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach</select></label>
                    <label>Bimestre para detalhamento <select class="entrada" name="bimestre">@foreach(range(1, 4) as $n)<option value="{{ $n }}" @selected($term === $n)>{{ $n }}º bimestre</option>@endforeach</select></label>
                    <button class="botao" type="submit">Consultar</button>
                </form>
            @else
                <p>Nenhum ano letivo cadastrado.</p>
            @endif
        </div>
    </section>
    @if ($year)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Indicadores de alfabetização</h2><p>Sondagem de escrita e leitura e observações pela rubrica da rede, em partes separadas.</p></div></div>
            <div class="folha-corpo">
                <p>Veja quantos alunos do 1º e do 2º ano foram avaliados e o resultado de escrita e leitura, por escola e por bimestre.</p>
                <p class="texto-ajuda">São números da própria rede, sem ligação com o ICA ou o Saeb. Para abrir, o sistema pede o código de confirmação em duas etapas.</p>
            </div>
        </section>
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>{{ $school ? 'Turmas de alfabetização' : 'Escolas de alfabetização' }}</h2><p>Acesso às rotinas pedagógicas, sem distribuição nominal ou contagens brutas.</p></div></div>
            <div class="folha-corpo">
                <ul>
                    @forelse ($school ? $classes : $schools as $item)
                        <li>
                            @if ($school)
                                {{-- AU-039: a sondagem por aluno abre só para quem lança na turma. --}}
                                @if (app(\App\Academics\SondagemAccess::class)->canOpen(auth()->user(), $municipality, $school, $item))
                                    <a href="{{ route('school.literacy.classroom', [...$schoolParams, 'turma' => $item->id, 'bimestre' => $term]) }}">{{ $item->name }}</a>
                                @else
                                    {{ $item->name }} <small class="texto-ajuda">(a sondagem por aluno fica com a escola)</small>
                                @endif
                            @else
                                <a href="{{ route('school.literacy.panel', [...$params, 'escola' => $item->id, 'ano' => $year->id, 'bimestre' => $term]) }}">{{ $item->name }}</a>
                            @endif
                        </li>
                    @empty
                        <li>Nenhuma turma ou escola elegível encontrada.</li>
                    @endforelse
                </ul>
            </div>
        </section>
        @if ($nominal)
            <section class="folha">
                <div class="folha-cabecalho"><div><h2>Alunos para avaliação de reforço</h2><p>Sondagem do {{ $term }}º bimestre: escrita ainda não alfabética ou leitura ainda sem fluência em textos. Avalie as necessidades de cada estudante.</p></div></div>
                <div class="rolagem alfabetizacao-rolagem"><table class="tabela alfabetizacao-tabela">
                    <thead><tr><th scope="col">Aluno</th><th scope="col">Escrita</th><th scope="col">Leitura</th><th scope="col">Sondagem</th></tr></thead>
                    <tbody>
                    @forelse ($support as $item)
                        <tr><th scope="row">{{ $item['enrollment']->student->full_name }}</th><td>{{ \App\Models\Tenant\LiteracyAssessment::WRITING[$item['assessment']->writing] }}</td><td>{{ \App\Models\Tenant\LiteracyAssessment::READING[$item['assessment']->reading] }}</td><td><a href="{{ route('school.literacy.classroom', [...$schoolParams, 'turma' => $item['enrollment']->school_class_id, 'bimestre' => $term]) }}">Consultar turma</a></td></tr>
                    @empty
                        <tr><td colspan="4">Nenhuma sondagem registrada atende ao critério de triagem.</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
                <div class="folha-corpo"><p class="texto-ajuda">Lista restrita à escola. Alunos sem sondagem devem ser avaliados e não são classificados automaticamente.</p></div>
            </section>
        @elseif (! $school)
            <section class="folha">
                <div class="folha-cabecalho"><div><h2>Política do ciclo de alfabetização</h2><p>Configuração por ano letivo e série, exclusiva da gestão municipal.</p></div></div>
                <div class="folha-corpo">
                    <form method="POST" action="{{ route('literacy.settings', $params) }}" class="alfabetizacao-form">
                        @csrf
                        <input type="hidden" name="ano" value="{{ $year->id }}">
                        <label>1º ano <select class="entrada" name="retain_first"><option value="1" @selected($settings[1])>Permite retenção</option><option value="0" @selected(!$settings[1])>Ciclo sem retenção</option></select></label>
                        <label>2º ano <select class="entrada" name="retain_second"><option value="1" @selected($settings[2])>Permite retenção</option><option value="0" @selected(!$settings[2])>Ciclo sem retenção</option></select></label>
                        <button class="botao" type="submit">Salvar política</button>
                    </form>
                    <p class="texto-ajuda">Sem retenção, apenas a sugestão Retido passa a Aprovado com acompanhamento. A secretaria ou direção continua confirmando a decisão. Resultados já confirmados não são modificados. Até a configuração expressa, mantém-se a regra anterior.</p>
                </div>
            </section>
        @endif
    @endif
@endsection
