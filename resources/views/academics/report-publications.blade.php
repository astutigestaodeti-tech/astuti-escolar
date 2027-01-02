@extends('layouts.municipal')
@section('title', 'Publicação de boletins')
@section('body-class', 'pagina-notas')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
@endphp
@section('trilha')
    <a href="{{ route('school.classes.show', $params) }}">{{ $class->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Publicação de boletins</span>
@endsection
@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Publicação de boletins</h1><p>{{ $class->name }} · {{ $school->name }} · {{ $class->schoolYear->year }}</p></div>
        <a class="botao secundario" href="{{ route('school.classes.show', $params) }}">Voltar à turma</a>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
    <section class="folha" aria-labelledby="titulo-periodos-publicacao">
        <div class="folha-cabecalho"><div><h2 id="titulo-periodos-publicacao">Períodos e versões</h2><p>Somente a direção publica depois do fechamento, com segundo fator recente. O conselho não é requisito.</p></div></div>
        <div class="folha-corpo politica-avaliacao-form">
            <p>O boletim congela as informações até o período escolhido. Correções nas notas, chamadas ou justificativas não modificam a publicação; publique nova versão com motivo. As anteriores permanecem substituídas no histórico.</p>
            @foreach ($periods as $period)
                @php
                    $versions = $publications->get($period->id, collect());
                    $latest = $versions->first();
                @endphp
                <div class="politica-avaliacao-form">
                    <h3>{{ $period->number }}º {{ $period->kind }} · {{ $period->closed_at ? 'Fechado' : 'Aberto' }}</h3>
                    @forelse ($versions as $version)
                        <p>Versão {{ $version->version }} · {{ $version->published_at->format('d/m/Y H:i') }} · {{ \App\Support\Plural::de($version->snapshots_count, 'boletim', 'boletins') }} · {{ $version->id === $latest->id ? 'Vigente' : 'Substituída' }}. <a href="{{ route('school.classes.report-publications.print', [...$params, 'publicacao' => $version->id]) }}">Imprimir os boletins desta versão</a></p>
                        @if ($version->id === $latest->id && $attendanceReview->contains($version->id))<p class="texto-ajuda" role="note">A revisar: frequência diária corrigida. Confira e publique nova versão com motivo.</p>@endif
                        @if ($version->id === $latest->id && $allocationReview->contains($version->id))<p class="texto-ajuda" role="note">A revisar: alocação de turma alterada. Confira a matrícula antes de nova publicação.</p>@endif
                        @if ($version->reason)<p class="parecer-texto">Motivo: {{ $version->reason }}</p>@endif
                    @empty
                        <p>Ainda não publicado.</p>
                    @endforelse
                    <p><a href="{{ route('school.classes.report-publications.review', [...$params, 'periodo' => $period->id]) }}">Conferir os boletins antes de publicar</a></p>
                    @if ($period->closed_at)
                        <form method="POST" action="{{ route('school.classes.report-publications.store', $params) }}" class="politica-avaliacao-form">
                            @csrf
                            <input type="hidden" name="school_year_id" value="{{ $class->school_year_id }}">
                            <input type="hidden" name="periodo" value="{{ $period->id }}">
                            <input type="hidden" name="version" value="{{ $latest?->version ?? 0 }}">
                            @if ($latest)
                                <label class="rotulo" for="publicar-motivo-{{ $period->id }}">Motivo da nova publicação
                                    <textarea class="entrada" id="publicar-motivo-{{ $period->id }}" name="reason" minlength="10" maxlength="500" rows="3" required></textarea>
                                </label>
                            @endif
                            <div class="formulario-acoes"><button class="botao" type="submit">{{ $latest ? 'Publicar nova versão' : 'Publicar boletins da turma' }}</button></div>
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    </section>
@endsection
