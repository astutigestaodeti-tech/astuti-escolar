@extends('layouts.documento')

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route('school.students.certificates.create', [$municipality->slug, $school->id, $document->student_id]);
    $nomeMunicipioDocumento = $payload['municipality'];
    $brasaoDocumento = $payload['crest'];
    $dataEmissaoDocumento = $payload['issued_at'];
    $emissorDocumento = $payload['issuer'];
    $naturalidade = trim(($payload['birthplace'] ?? '').(! empty($payload['birth_state']) ? '/'.$payload['birth_state'] : ''), '/');
    $identificacaoAluno = collect([
        ! empty($payload['birth_date']) ? 'com data de nascimento em '.$payload['birth_date'] : null,
        $naturalidade !== '' ? 'natural de '.$naturalidade : null,
        ! empty($payload['nationality']) ? 'de nacionalidade '.$payload['nationality'] : null,
        ! empty($payload['ra']) ? 'RA '.$payload['ra'] : null,
    ])->filter()->map(fn ($parte) => ', '.$parte)->implode('');
@endphp

@section('title', \App\Models\Tenant\IssuedDocument::CERTIFICATES[$document->kind])

@push('head')
<style>
    .cert-texto { text-align: center; font-size: 1.2em; margin: 1rem auto; max-width: 95%; }
    .cert-assinaturas { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 2rem; margin: 2rem 0 1rem; text-align: center; }
    .cert-assinaturas span { display: block; border-top: 1px solid currentColor; padding-top: .3rem; }
    .cert-verificacao { display: flex; flex-wrap: wrap; align-items: center; gap: 1rem; font-size: .85em; overflow-wrap: anywhere; }
    .cert-verificacao svg { width: 72px; height: 72px; }
    .cert-verificacao div { min-width: 0; flex: 1 1 200px; }
    @media print { .cert-assinaturas, .cert-verificacao { break-inside: avoid; } }
</style>
@endpush

@section('content')
    @if ($document->revoked_at)
        <p role="alert"><strong>DOCUMENTO REVOGADO - sem validade</strong></p>
    @endif
    <p class="cert-texto">A unidade escolar <strong>{{ $payload['school']['name'] }}</strong> {{ $document->kind === 'completion_certificate' ? 'certifica' : 'declara' }} que <strong>{{ $payload['student'] }}</strong>{{ $identificacaoAluno }}, concluiu a etapa de <strong>{{ $payload['stage'] }}</strong>, no ano letivo de {{ $payload['year'] }}, conforme resultado final confirmado e encerramento registrado em {{ $payload['closed_on'] }}.</p>
    <p>Livro: {{ $payload['book'] ?? 'Não informado' }} · Folha: {{ $payload['page'] ?? 'Não informada' }} · Registro: {{ $payload['register'] ?? 'Não informado' }}</p>
    <div class="cert-assinaturas">
        <span>Assinatura da direção escolar</span>
        <span>Assinatura da secretaria escolar</span>
    </div>
    <div class="cert-verificacao">
        {!! $qr !!}
        <div>
            <strong>Verificação de autenticidade</strong><br>
            Código: {{ $document->verification_code }}<br>
            SHA-256: {{ $document->declaration_snapshot['sha256'] }}<br>
            {{ route('documents.verify', ['codigo' => $document->verification_code]) }}
        </div>
    </div>
@endsection
