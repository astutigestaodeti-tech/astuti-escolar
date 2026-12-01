@extends('layouts.municipal')

@section('title', 'Grade semanal de aulas')

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
    $minimumStart = $latest ? max(today()->toDateString(), $year->start_date->toDateString(), $latest->starts_on->copy()->addDay()->toDateString()) : $year->start_date->toDateString();
@endphp

@section('trilha')
    <a href="{{ route('school.classes.show', $params) }}">{{ $class->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Grade semanal de aulas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Planejamento letivo</span><h1>Grade semanal de aulas</h1>
            <p>{{ $class->name }} - {{ $year->year }}. Quantidades de aulas e duração em minutos.</p></div>
        <a class="botao secundario" href="{{ route('school.classes.show', $params) }}">Voltar à turma</a>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <section class="folha" aria-labelledby="grade-resumo">
        <div class="folha-cabecalho"><div><h2 id="grade-resumo">Previsão anual e matriz curricular</h2><p>A previsão não altera a carga oficial da matriz.</p></div></div>
        <div class="folha-corpo">
            @if ($matrix === null)
                <p>Unidade diária. Etapa polivalente ou sem matriz por componente disponível.</p>
            @else
                <p>Matriz curricular, versão {{ $matrix->version }}. Sem cobertura integral da grade, a previsão anual é desconhecida.</p>
                <div class="rolagem">
                    <table class="tabela">
                        <thead><tr><th scope="col">Componente</th><th scope="col">Aulas previstas</th><th scope="col">Horas-relógio</th><th scope="col">Horas da matriz</th><th scope="col">Diferença (h)</th></tr></thead>
                        <tbody>
                        @foreach ($matrix->components as $component)
                            @php($item = $annual[$component['component_id']])
                            <tr><th scope="row">{{ $component['name'] }}</th>
                                <td>{{ $item['planned_lessons'] ?? 'Desconhecido' }}</td>
                                <td>{{ $item['hours'] === null ? 'Desconhecido' : number_format($item['hours'], 2, ',', '.') }}</td>
                                <td>{{ number_format($component['hours'], 2, ',', '.') }}</td>
                                <td>{{ $item['hours'] === null ? 'Não calculada' : number_format($item['hours'] - $component['hours'], 2, ',', '.') }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
    @if ($canWrite && $matrix && $minimumStart <= $year->end_date->toDateString())
        <section class="folha" aria-labelledby="grade-nova">
            <div class="folha-cabecalho"><div><h2 id="grade-nova">Registrar vigência</h2><p>{{ $latest ? 'A grade anterior permanece preservada. A nova vigência pode começar a partir de hoje.' : 'A primeira vigência pode começar no início do ano letivo, fora de períodos fechados. Justifique se começar antes de hoje.' }}</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('school.classes.weekly-schedule.store', $params) }}">
                    @csrf
                    <input type="hidden" name="matrix_id" value="{{ $matrix->id }}">
                    <input type="hidden" name="expected_version" value="{{ $latest?->version ?? 0 }}">
                    <div class="formulario-grade">
                        <div class="formulario-campo"><label class="rotulo" for="grade-inicio">Início da vigência</label>
                            <input class="entrada" id="grade-inicio" name="starts_on" type="date" min="{{ $minimumStart }}" max="{{ $year->end_date->toDateString() }}" value="{{ old('starts_on', $minimumStart) }}" required></div>
                        <div class="formulario-campo"><label class="rotulo" for="grade-fim">Fim da vigência</label>
                            <input class="entrada" id="grade-fim" name="ends_on" type="date" min="{{ $minimumStart }}" max="{{ $year->end_date->toDateString() }}" value="{{ old('ends_on', $year->end_date->toDateString()) }}" required></div>
                        <div class="formulario-campo"><label class="rotulo" for="grade-minutos">Duração da hora-aula (minutos)</label>
                            <input class="entrada" id="grade-minutos" name="lesson_minutes" type="number" min="1" max="1440" value="{{ old('lesson_minutes', $latest?->lesson_minutes) }}" required></div>
                    </div>
                    <p class="texto-ajuda">Informe a quantidade de aulas de cada componente por dia. Zero significa nenhuma aula prevista.</p>
                    <div class="rolagem">
                        <table class="tabela">
                            <thead><tr><th scope="col">Componente</th>@foreach ($weekdays as $day)<th scope="col">{{ $day }}</th>@endforeach</tr></thead>
                            <tbody>
                            @foreach ($matrix->components as $component)
                                <tr><th scope="row">{{ $component['name'] }}</th>
                                    @foreach ($weekdays as $day => $label)
                                        @php($id = $component['component_id'].'-'.$day)
                                        <td><label class="sr-only" for="grade-{{ $id }}">{{ $component['name'] }} - {{ $label }}</label>
                                            <input class="entrada" id="grade-{{ $id }}" name="counts[{{ $component['component_id'] }}][{{ $day - 1 }}]" type="number" min="0" max="24" required value="{{ old('counts.'.$component['component_id'].'.'.($day - 1), $latest?->weekly_counts[$component['component_id']][$day - 1] ?? 0) }}"></td>
                                    @endforeach
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <label class="rotulo" for="grade-motivo">Motivo {{ $latest ? '*' : '(obrigatório se o início for anterior a hoje)' }}</label>
                    <textarea class="entrada" id="grade-motivo" name="reason" maxlength="500" rows="2" @if ($latest) required minlength="10" @endif>{{ old('reason') }}</textarea>
                    <p class="texto-ajuda">Não inclua nomes ou informações pessoais no motivo. A gravação exige segundo fator recente.</p>
                    <div class="formulario-acoes"><button class="botao" type="submit">Registrar vigência</button></div>
                </form>
            </div>
        </section>
    @endif
    <section class="folha" aria-labelledby="grade-historico">
        <div class="folha-cabecalho"><h2 id="grade-historico">Vigências registradas</h2></div>
        <div class="folha-corpo">
            @forelse ($versions as $version)
                @php($effectiveEnd = $versions->get($loop->index + 1) ? $version->ends_on->copy()->min($versions->get($loop->index + 1)->starts_on->copy()->subDay()) : $version->ends_on)
                <p><strong>Versão {{ $version->version }}</strong> - {{ $version->starts_on->format('d/m/Y') }} a {{ $effectiveEnd->format('d/m/Y') }} - {{ $version->lesson_minutes }} minutos por aula.</p>
            @empty
                <p>Nenhuma grade semanal registrada.</p>
            @endforelse
        </div>
    </section>
@endsection
