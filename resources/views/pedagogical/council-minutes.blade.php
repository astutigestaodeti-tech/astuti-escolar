@extends('layouts.municipal')

@section('title', 'Ata do conselho de classe')
@section('body-class', 'impressao-ata-conselho')
@section('timbre-proprio', 'sim')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/ata-conselho.css') }}?v={{ filemtime(public_path('css/ata-conselho.css')) }}">
    <script type="module" src="{{ asset('js/council-minutes-print.js') }}"></script>
@endpush

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Gestão pedagógica</span><h1>Ata do conselho de classe</h1><p>Consulta interna para impressão sob demanda.</p></div>
        <div class="acoes-titulo">
            <a class="botao secundario" href="{{ route('pedagogical.council.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id, 'periodo' => $period->id]) }}">Voltar ao conselho</a>
            <button class="botao" type="button" data-action="print-council-minutes">Imprimir</button>
        </div>
    </div>
    <article class="folha ata-conselho" aria-labelledby="titulo-ata-conselho">
        <div class="folha-corpo">
            <x-documento.timbre :municipality="$municipality" :school-name="$school->name" />
            <h2 id="titulo-ata-conselho">Ata do conselho de classe</h2>
            <p class="ata-aviso">Consulta interna do registro atual. Não constitui emissão oficial de documento. Uso restrito à escola.</p>
            <dl class="ata-identificacao">
                <div><dt>Escola</dt><dd>{{ $school->name }}</dd></div>
                <div><dt>Turma</dt><dd>{{ $class->name }}</dd></div>
                <div><dt>Ano letivo</dt><dd>{{ $year->year }}</dd></div>
                <div><dt>Período</dt><dd>{{ $period->number }}º {{ $period->kind }} ({{ $period->starts_on->format('d/m/Y') }} a {{ $period->ends_on->format('d/m/Y') }})</dd></div>
                <div><dt>Situação do conselho</dt><dd>{{ \App\Models\Tenant\ClassCouncil::STATUSES[$status] }}</dd></div>
                <div><dt>Data da reunião</dt><dd>{{ $council?->meeting_date?->format('d/m/Y') ?? 'Não informada' }}</dd></div>
            </dl>
            <section class="ata-reuniao">
                <h3>Participantes</h3>
                <p>{{ $council?->participants ?: 'Não informados' }}</p>
                <h3>Encaminhamentos da turma</h3>
                <p>{{ $council?->class_actions ?: 'Não registrados' }}</p>
            </section>
            @unless ($director)
                <p class="ata-aviso">Observações individuais são restritas à direção e à coordenação, conforme a permissão do conselho.</p>
            @endunless
            <div class="ata-rolagem">
                <table class="ata-deliberacoes {{ $director ? 'ata-direcao' : 'ata-professor' }}">
                    <caption class="sr-only">Deliberações por aluno do período</caption>
                    <thead>
                        <tr class="ata-contexto"><th colspan="{{ $director ? 4 : 3 }}">Deliberações por aluno | {{ $school->name }} | {{ $class->name }} | {{ $year->year }} | {{ $period->number }}º {{ $period->kind }}</th></tr>
                        <tr><th scope="col">Aluno</th><th scope="col">Parecer</th><th scope="col">Encaminhamento</th>@if ($director)<th scope="col">Observação</th>@endif</tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <th scope="row">{{ $row['name'] }}</th>
                                <td>{{ $row['opinion'] ?: 'Não registrado' }}</td>
                                <td>{{ $row['referral'] ?? 'Não registrado' }}</td>
                                @if ($director)<td>{{ $row['observation'] ?: 'Não registrada' }}</td>@endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $director ? 4 : 3 }}">Nenhum aluno vinculado à turma neste período.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </article>
@endsection
