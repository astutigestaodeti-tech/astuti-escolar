@extends('layouts.documento')

@section('title', 'Relatório por período do Sistema Presença')
@section('documento-classe', 'documento-relatorio-presenca')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/presenca-relatorio-periodo.css') }}?v={{ filemtime(public_path('css/presenca-relatorio-periodo.css')) }}">
@endpush

@php
    $voltarDocumento = $urlRelatorio;
    $orientacaoDocumento = 'portrait';
    $escolaDocumento = $school;
    $dataEmissaoDocumento = $emissao;

    $identificacaoDocumento = [
        'Abrangência' => $tituloEscopo,
        'Exercício' => $ano?->year ?? 'Sem ano letivo',
        'Período' => \App\Attendance\SistemaPresenca::rotulo($periodo),
        'Seleção' => $incluirEmDia
            ? 'Todas as situações'
            : 'Somente situações de atenção',
    ];
@endphp

@section('content')
    <div class="relatorio-presenca-finalidade">
        <p>Relação nominal de acompanhamento da frequência escolar para reunião intersetorial da Educação com a Assistência Social e o CRAS.</p>

        <p>A inclusão nesta relação não identifica o aluno como beneficiário do Bolsa Família. Os dados representam a apuração escolar local.</p>
    </div>

    @include('presence.report-data')
@endsection

@section('documento-rodape')
    <footer class="doc-rodape relatorio-presenca-rodape">
        <p>
            <strong>Uso restrito - reunião intersetorial Educação e Assistência Social</strong>
        </p>

        <p>Documento de trabalho institucional. Preserve a confidencialidade dos dados dos alunos.</p>
    </footer>
@endsection
