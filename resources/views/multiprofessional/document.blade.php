@extends('layouts.documento')
@section('title', 'Encaminhamento à rede de proteção')
@php
    $destinations = \App\Models\Tenant\MultiprofessionalReferral::DESTINATIONS;
@endphp
@php
    $escolaDocumento = $entry->school;
@endphp
@php
    $voltarDocumento = route('team.show', ['municipio' => $municipality->slug, 'pedido' => $entry->id]);
    $identificacaoDocumento = ['Data do encaminhamento' => $referral->referred_on->format('d/m/Y')];
@endphp

@section('content')
    <section class="folha declaracao-papel">
        <div class="folha-corpo">

            <h2 class="declaracao-titulo">Encaminhamento à rede de proteção</h2>
            <p>Destinatário: <strong>{{ $destinations[$referral->destination] }}</strong>.</p>
            <p>Estudante: <strong>{{ $entry->student->full_name }}</strong>.</p>
            <p>Data do encaminhamento: {{ $referral->referred_on->format('d/m/Y') }}.</p>
            <p>Solicita-se a avaliação das providências pertinentes pelo serviço destinatário, no âmbito da atuação articulada da rede de proteção e educação. Solicitamos retorno institucional à equipe multiprofissional.</p>
            <p>Este documento não contém avaliação técnica, diagnóstico, parecer ou prontuário e não os substitui.</p>
            <div class="declaracao-assinatura"><span>Assinatura da profissional responsável</span></div>

        </div>
    </section>
@endsection
