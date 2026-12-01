@extends('layouts.municipal')

@section('timbre-proprio', '1')
@section('title', 'Boletim publicado')
@section('body-class', 'pagina-boletim')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush
@php($studentParams = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id])
@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Boletim publicado</span>
@endsection
@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Boletim publicado</h1><p>Conteúdo congelado, independente de lançamentos posteriores.</p></div>
        <div class="acoes-titulo"><button class="botao" type="button" data-action="print-report-card">Imprimir boletim A4</button></div>
    </div>
    @include('academics.partials.report-publication-navigation')
    <section class="folha boletim-folha" aria-labelledby="titulo-boletim">
        <div class="folha-corpo so-impressao"><x-documento.timbre :municipality="$municipality" :school-name="$content['school']" :school-inep="$school->inep_code" /></div>
        <div class="folha-cabecalho"><div><h2 id="titulo-boletim">Boletim publicado · versão {{ $publication->version }}</h2>
            <p>{{ $content['through'] }} · {{ $superseded ? 'Versão substituída' : 'Versão vigente' }} · {{ $publication->published_at->format('d/m/Y H:i') }}</p></div></div>
        <div class="folha-corpo">
            <dl class="boletim-identificacao">
                <div><dt>Aluno</dt><dd>{{ $content['student'] }}</dd></div>
                <div><dt>Escola</dt><dd>{{ $content['school'] }}</dd></div>
                <div><dt>Turma</dt><dd>{{ $content['class'] }}</dd></div>
                <div><dt>Ano letivo</dt><dd>{{ $content['year'] }}</dd></div>
                @if ($content['numeric'])<div><dt>Média de referência</dt><dd>{{ $content['minimum'] }}</dd></div>@endif
            </dl>
            @if ($content['numeric'])
                <p class="texto-ajuda">Política versão {{ $content['policy_version'] }} · escala {{ $content['maximum'] }} · fórmula {{ $content['formula'] === 'weighted' ? 'ponderada' : 'aritmética' }}. Ausência de nota não significa zero.</p>
            @endif
            <p>Informações de acompanhamento até {{ $content['through'] }}. Não constituem confirmação do resultado final.</p>
        </div>
        @if ($content['numeric'])
            <div class="rolagem boletim-rolagem">
                <table class="tabela boletim-tabela">
                    <thead><tr><th scope="col">Componente curricular</th>
                        @foreach ($content['periods'] as $item)<th scope="col">{{ $item['label'] }}<small>{{ $item['closed'] ? 'Fechado' : 'Aberto' }}</small></th>@endforeach
                        <th scope="col">Média</th><th scope="col">Situação</th>@isset($content['component_frequency'])<th scope="col">Frequência complementar</th>@endisset</tr></thead>
                    <tbody>
                        @foreach ($content['rows'] as $row)
                            <tr><th scope="row">{{ $row['component'] }}</th>
                                @foreach ($row['marks'] as $mark)<td class="numero">{{ $mark }}</td>@endforeach
                                <td class="numero">{{ $row['mean'] }}</td><td>{{ $row['status'] }} @if ($row['recovery'])<small>Recuperação final aplicada</small>@endif</td>
                                @isset($content['component_frequency'])<td>{{ \App\Academics\ComponentAttendance::display($row['component_frequency'] ?? []) }}</td>@endisset
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @isset($content['component_frequency'])
            <div class="folha-corpo"><p class="texto-ajuda">Frequência complementar por componente no período acumulado. Não substitui a frequência diária oficial.</p>
                @unless($content['numeric'])@include('academics.partials.component-frequency', ['frequency' => $content['component_frequency']])@endunless
            </div>
        @endisset
        @if ($content['opinions'])
            <div class="folha-corpo boletim-pareceres">
                <h3>Parecer descritivo por período</h3>
                @foreach ($content['opinions'] as $opinion)
                    <h4>{{ $opinion['period'] }}</h4>
                    <p class="parecer-texto">{{ $opinion['text'] ?? 'Ainda não registrado.' }}</p>
                    @if ($opinion['date'])<small>{{ $opinion['reviewed'] ? 'Revisado pela coordenação' : 'Registrado pelo professor' }} · {{ $opinion['date'] }}</small>@endif
                @endforeach
            </div>
        @endif
        @if ($content['origins'] || $content['external'])
            <div class="folha-corpo boletim-pareceres">
                <h3>Notas recebidas em transferência</h3>
                <p>Registros de origem separados, sem conversão automática.</p>
                @foreach ($content['origins'] as $origin)
                    <h4>{{ $origin['school'] }} · {{ $origin['class'] }} · {{ $origin['date'] }}</h4>
                    @foreach ($origin['data']['rows'] as $row)
                        @if (collect($row['marks'])->contains(fn ($mark) => $mark !== '-'))
                            <p><strong>{{ $row['component'] }}</strong> · escala {{ $origin['data']['maximum'] }}:
                                @foreach ($row['marks'] as $i => $mark)
                                    @if ($mark !== '-'){{ $origin['data']['periods'][$i]['label'] }}: {{ $mark }}; @endif
                                @endforeach
                            </p>
                        @endif
                    @endforeach
                    @include('academics.partials.report-snapshot-external', ['records' => $origin['data']['external']])
                @endforeach
                @include('academics.partials.report-snapshot-external', ['records' => $content['external']])
            </div>
        @endif
        <div class="folha-corpo">
            <p><strong>Frequência registrada:</strong> {{ $content['frequency'] === null ? 'Ainda não há chamadas registradas.' : number_format($content['frequency'], 1, ',', '.').'% ('.$content['present'].' presenças em '.$content['sessions'].' registros)' }}</p>
            <p class="boletim-rodape">Publicado pela direção em {{ $publication->published_at->format('d/m/Y H:i') }}. Uso interno e da família.</p>
        </div>
        <div class="folha-corpo so-impressao"><x-documento.rodape :municipality="$municipality" :school="$school" /></div>
    </section>
    <script src="{{ asset('js/boletim-imprimir.js') }}" defer></script>
@endsection
