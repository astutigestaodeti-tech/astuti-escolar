@extends('layouts.municipal')

@section('title', 'Apoio escolar PAE/AVE')
@section('body-class', 'pagina-apoio')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('school.students.show', \Illuminate\Support\Arr::only($params, ['municipio', 'escola', 'aluno'])) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Apoio escolar PAE/AVE</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Apoio escolar funcional</span><h1>Apoio escolar PAE/AVE</h1><p>{{ $student->full_name }} | {{ $school->name }} | Ano letivo {{ $year->year }}</p></div>
        <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.support.daily', [...\Illuminate\Support\Arr::only($params, ['municipio', 'escola']), 'dia' => $day]) }}">Cobertura diária da escola</a></div>
    </div>
    @include('educacao-especial.apoio-aviso')
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->has('apoio_escolar'))<div class="status-erro" role="alert">{{ $errors->first('apoio_escolar') }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Consultar por data</h2><p>Selecione o dia do período de necessidade a consultar, inclusive planejamento futuro.</p></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('school.students.support.show', $params) }}" class="apoio-form">
                <label>Data de referência <input class="entrada" type="date" name="dia" value="{{ $day }}" required></label>
                <div class="acoes-linha"><button class="botao" type="submit">Consultar</button></div>
            </form>
        </div>
    </section>
    @if ($canWrite)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Registrar necessidade funcional</h2><p>Uma função por período, sem sobreposição. Fim exclusivo: o apoio não integra o último dia informado.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('school.students.support.need', $params) }}" class="apoio-form">
                    @csrf
                    <label>Função <select class="entrada" name="funcao" required><option value="">Selecione</option>@foreach ($rows as $row)<option value="{{ $row['code'] }}">{{ $row['label'] }}</option>@endforeach</select></label>
                    <div class="apoio-grade">
                        <label>Início <input class="entrada" type="date" name="inicio" min="{{ $start }}" value="{{ max($day, $start) }}" required></label>
                        <label>Fim exclusivo <input class="entrada" type="date" name="fim" required></label>
                    </div>
                    <div class="acoes-linha"><button class="botao" type="submit">Registrar necessidade</button></div>
                </form>
            </div>
        </section>
    @else
        <p role="status">Vínculo ou ano indisponível para novas gravações. A consulta não altera direitos.</p>
    @endif
    @foreach ($rows as $row)
        @php
            $need = $row['need'];
            $head = $row['head'];
            $assignment = $row['assignmentHead'];
        @endphp
        <section class="folha" aria-labelledby="apoio-funcao-{{ $row['code'] }}">
            <div class="folha-cabecalho"><div><h2 id="apoio-funcao-{{ $row['code'] }}">{{ $row['label'] }}</h2><p>{{ $states[$row['fact']['situacao']] }}</p></div></div>
            <div class="folha-corpo apoio-corpo">
                @if ($row['fact']['pendencia'])<p class="apoio-pendencia"><strong>Pendência:</strong> {{ $states[$row['fact']['situacao']] }}.</p>@endif
                @if ($need !== null)
                    <p>Necessidade de {{ \Illuminate\Support\Carbon::parse($need->valid_from)->format('d/m/Y') }} até {{ \Illuminate\Support\Carbon::parse($need->valid_until)->format('d/m/Y') }} (fim exclusivo).</p>
                    <div class="apoio-resumo">
                        <p><strong>Última decisão registrada:</strong> {{ $head === null ? 'Nenhuma' : 'Versão '.$head->revision.' - '.$decisionLabels[$head->decision_code].' (início '.\Illuminate\Support\Carbon::parse($head->effective_on)->format('d/m/Y').')' }}.</p>
                        <p><strong>Última atribuição registrada:</strong> {{ $assignment === null ? 'Nenhuma' : 'Versão '.$assignment->revision.' - '.($row['assignmentName'] ?? 'Sem profissional atribuído').' ('.\Illuminate\Support\Carbon::parse($assignment->valid_from)->format('d/m/Y').' a '.\Illuminate\Support\Carbon::parse($assignment->valid_until)->format('d/m/Y').', fim exclusivo)' }}.</p>
                        <p>As últimas versões registradas podem ter início futuro. A situação acima se refere ao dia consultado.</p>
                    </div>
                    @if ($canWrite && max($start, $need->valid_from, $head?->effective_on ?? $start) < $need->valid_until)
                        <form method="POST" action="{{ route('school.students.support.decision', $params) }}" class="apoio-form apoio-subform">
                            @csrf
                            <input type="hidden" name="necessidade" value="{{ $need->id }}">
                            @if ($head !== null)<input type="hidden" name="anterior" value="{{ $head->id }}">@endif
                            <h3>Registrar decisão pedagógica</h3>
                            <label>Decisão <select class="entrada" name="decisao" required><option value="">Selecione</option>@foreach ($decisionLabels as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                            <label>Início <input class="entrada" type="date" name="inicio" min="{{ max($start, $need->valid_from, $head?->effective_on ?? $start) }}" max="{{ \Illuminate\Support\Carbon::parse($need->valid_until)->subDay()->toDateString() }}" value="{{ max($start, $need->valid_from, $head?->effective_on ?? $start) }}" required></label>
                            <p>Uma nova decisão não herda automaticamente a escala anterior. Apoio não definido não é negativa de direito.</p>
                            <div class="acoes-linha"><button class="botao" type="submit">Registrar decisão</button></div>
                        </form>
                    @endif
                    @if ($canWrite && $row['decisions']->isNotEmpty() && max($start, $need->valid_from, $assignment?->valid_from ?? $start) < $need->valid_until)
                        <form method="POST" action="{{ route('school.students.support.assign', $params) }}" class="apoio-form apoio-subform">
                            @csrf
                            <input type="hidden" name="necessidade" value="{{ $need->id }}">
                            @if ($assignment !== null)<input type="hidden" name="anterior" value="{{ $assignment->id }}">@endif
                            <h3>Atribuir ou retirar profissional</h3>
                            <label>Decisão de apoio definido <select class="entrada" name="decisao" required>@foreach ($row['decisions'] as $decision)<option value="{{ $decision->id }}">Versão {{ $decision->revision }} - início {{ \Illuminate\Support\Carbon::parse($decision->effective_on)->format('d/m/Y') }}</option>@endforeach</select></label>
                            <label>Profissional cadastrado na escola <select class="entrada" name="profissional"><option value="">Sem profissional - retirar atribuição</option>@foreach ($staff as $professional)<option value="{{ $professional->id }}">{{ $professional->full_name }}</option>@endforeach</select></label>
                            @if ($staff === [])<p class="apoio-pendencia">Pendência: nenhum profissional ativo cadastrado nesta escola.</p>@endif
                            <div class="apoio-grade">
                                <label>Início <input class="entrada" type="date" name="inicio" min="{{ max($start, $need->valid_from, $assignment?->valid_from ?? $start) }}" value="{{ max($start, $need->valid_from, $assignment?->valid_from ?? $start, $row['decisions']->first()->effective_on) }}" required></label>
                                <label>Fim exclusivo <input class="entrada" type="date" name="fim" max="{{ $need->valid_until }}" value="{{ $need->valid_until }}" required></label>
                            </div>
                            <p>Confirme a função e o período. Selecionar sem profissional registra retirada explícita da escala, não encerra atendimento.</p>
                            <div class="acoes-linha"><button class="botao" type="submit">Registrar atribuição</button></div>
                        </form>
                    @endif
                @else
                    <p>Não há necessidade disponível neste recorte. Consulte outra data ou registre necessidade, se pertinente.</p>
                @endif
            </div>
        </section>
    @endforeach
@endsection
