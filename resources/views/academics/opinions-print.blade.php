@extends('layouts.documento')

@section('title')Pareceres da turma {{ $class->name }}@endsection

@php
    $perfil = \App\Models\Tenant\InstitutionProfile::current();
    $voltarDocumento = route('school.classes.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id, 'periodo' => $period?->id]);
    $identificacaoDocumento = ['Ano letivo' => $year->year, 'Período' => $period ? $period->number.'º '.$period->kind : null, 'Turma' => $class->name];
@endphp

@section('content')
    @forelse ($rows as $row)
        <article class="parecer-pagina">
            @unless ($loop->first)
                <x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" :perfil="$perfil" />
            @endunless
            <h2>Parecer descritivo</h2>
            <p><strong>Aluno:</strong> {{ $row['entry']->student->full_name }}</p>
            <p><strong>Turma:</strong> {{ $class->name }} · Ano letivo {{ $year->year }} · {{ $period->number }}º {{ $period->kind }}</p>
            <p>Versão {{ $row['latest']->revision }} · {{ $row['latest']->created_at->format('d/m/Y H:i') }} · {{ $row['latest']->reviewed_at ? 'Revisado pela coordenação' : 'Revisão opcional pendente' }}</p>
            <div class="parecer-corpo">{{ $row['latest']->opinion }}</div>
        </article>
    @empty
        <p>Nenhum parecer vigente para impressão neste período.</p>
    @endforelse
@endsection
