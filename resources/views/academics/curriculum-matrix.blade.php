@extends('layouts.municipal')

@section('title', 'Matriz curricular anual')
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('academic.periods.index', ['municipio' => $municipality->slug, 'ano' => $year->id]) }}">Períodos avaliativos</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Matriz curricular anual</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Configuração da rede</span><h1>Matriz curricular anual</h1>
            <p>Ano letivo {{ $year->year }}. Carga prevista em horas, por etapa Inep.</p></div>
        <a class="botao secundario" href="{{ route('academic.periods.index', ['municipio' => $municipality->slug, 'ano' => $year->id]) }}">Voltar aos períodos</a>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @php
        $params = ['municipio' => $municipality->slug, 'ano' => $year->id];
        $existing = collect($current?->components ?? [])->keyBy('component_id');
    @endphp
    <section class="folha" aria-labelledby="matriz-titulo">
        <div class="folha-cabecalho"><div><h2 id="matriz-titulo">Etapa e componentes</h2><p>Somente a gestão municipal configura a matriz.</p></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('academic.curriculum-matrix.index', $params) }}" class="notas-filtros">
                <label for="matriz-etapa">Etapa
                    <select id="matriz-etapa" name="etapa">
                        @foreach ($stages as $stageCode => $label)
                            <option value="{{ $stageCode }}" @selected($code === $stageCode)>{{ $label }} ({{ $stageCode }})</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="botao secundario">Consultar etapa</button>
            </form>
            <p class="texto-ajuda">{{ $current ? 'Versão vigente: '.$current->version.'.' : 'Matriz não informada.' }} Deixe vazio o componente que não integra esta etapa. Não estime a carga.</p>
            <form method="POST" action="{{ route('academic.curriculum-matrix.store', $params) }}">
                @csrf
                <input type="hidden" name="code" value="{{ $code }}">
                <input type="hidden" name="expected_version" value="{{ $current?->version ?? 0 }}">
                <div class="rolagem notas-rolagem">
                    <table class="tabela notas-tabela">
                        <thead><tr><th scope="col">Componente</th><th scope="col">Horas anuais previstas</th></tr></thead>
                        <tbody>
                            @foreach ($components as $component)
                                <tr><th scope="row">{{ $component->name }}</th><td>
                                    <label class="sr-only" for="horas-{{ $component->id }}">Horas de {{ $component->name }}</label>
                                    <input class="entrada" id="horas-{{ $component->id }}" name="hours[{{ $component->id }}]" inputmode="decimal" maxlength="7" value="{{ old('hours.'.$component->id, $existing->get($component->id)['hours'] ?? '') }}">
                                </td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <label class="rotulo" for="motivo-matriz">Motivo da nova versão {{ $current ? '*' : '(opcional)' }}
                    <textarea class="entrada" name="reason" id="motivo-matriz" rows="2" maxlength="500" @if ($current) required minlength="10" @endif>{{ old('reason') }}</textarea>
                </label>
                <div class="formulario-acoes"><button type="submit" class="botao">Registrar versão</button></div>
                <p class="texto-ajuda">Para registrar a versão, confirme o segundo fator de autenticação.</p>
            </form>
        </div>
    </section>
    <section class="folha" aria-labelledby="matriz-versoes">
        <div class="folha-cabecalho"><h2 id="matriz-versoes">Versões registradas</h2></div>
        <div class="folha-corpo">
            @forelse ($versions as $version)
                <p><strong>Versão {{ $version->version }}</strong> - {{ $version->created_at->format('d/m/Y H:i') }} - {{ number_format(array_sum(array_column($version->components, 'hours')), 2, ',', '.') }} h. {{ $version->reason ?? 'Registro inicial' }}</p>
            @empty
                <p>Nenhuma versão registrada.</p>
            @endforelse
        </div>
    </section>
@endsection
