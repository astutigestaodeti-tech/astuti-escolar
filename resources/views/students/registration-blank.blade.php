@extends('layouts.documento')

@php
    $voltarDocumento = route('school.students.index', [$municipality->slug, $school->id]);
    $orientacaoDocumento = 'portrait';
    $groups = [
        'Identificação complementar' => ['Nome completo', 'RA', 'Nome social', 'Nascimento', 'Sexo', 'Nacionalidade', 'Naturalidade', 'CPF', 'RG', 'Certidão de nascimento'],
        'Endereço residencial' => ['Logradouro e número', 'Complemento', 'Bairro', 'Município/UF', 'CEP', 'Zona'],
        'Pais e responsáveis' => ['Nome', 'Vínculo', 'Responsável legal', 'Contato principal', 'Nome do segundo responsável', 'Vínculo'],
        'Contatos de emergência (telefones cadastrados)' => ['Telefone', 'Alternativo', 'Trabalho'],
        'Pessoas autorizadas para retirada' => ['Nome', 'Vínculo', 'Telefone', 'Validade'],
        'Matrículas ativas nesta escola' => ['Ano letivo', 'Turma', 'Etapa', 'Turno', 'Início'],
        'Transporte escolar' => ['Situação', 'Linha', 'Ponto'],
    ];
@endphp

@section('title', 'Ficha de matrícula em branco')

@push('head')
<style>
    .ficha-manual-grupo { margin: .65rem 0; break-inside: avoid; }
    .ficha-manual-grupo h2 { font-size: 1em; margin: .4rem 0; }
    .ficha-manual-campos { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: .5rem 1rem; }
    .ficha-manual-campo { min-width: 0; }
    .ficha-manual-campo span { display: block; min-height: 1.2rem; border-bottom: 1px solid currentColor; }
    .ficha-manual-foto { border: 1px solid currentColor; width: 30mm; height: 40mm; display: grid; place-items: center; }
    .ficha-manual-assinaturas { margin-top: 2rem; break-inside: avoid; }
    @media screen and (max-width: 500px) { .ficha-manual-campos { grid-template-columns: 1fr; } }
</style>
@endpush

@section('content')
    <p>Formulário para preenchimento manual. Após preenchido, guardar com acesso restrito à equipe autorizada.</p>
    <div class="ficha-manual-grupo"><h2>Foto do aluno</h2><div class="ficha-manual-foto">Foto 3 x 4</div></div>
    @foreach ($groups as $group => $fields)
        <section class="ficha-manual-grupo">
            <h2>{{ $group }}</h2>
            <div class="ficha-manual-campos">
                @foreach ($fields as $field)
                    <div class="ficha-manual-campo">{{ $field }}<span aria-hidden="true"></span></div>
                @endforeach
            </div>
        </section>
    @endforeach
    <section class="ficha-manual-grupo">
        <h2>Alertas graves de saúde e cuidados essenciais</h2>
        <p>Quando necessário, registrar somente no procedimento restrito da escola. Não incluir CID, diagnóstico, laudo ou texto clínico nesta ficha.</p>
        <div class="ficha-manual-campo">Encaminhamento ao registro restrito (sim/não)<span aria-hidden="true"></span></div>
    </section>
    <section class="ficha-manual-grupo">
        <h2>Educação especial (categorias e situação do AEE)</h2>
        <p>Preencher as informações sensíveis no registro restrito, conforme necessidade.</p>
        <div class="ficha-manual-campo">Encaminhamento ao registro restrito (sim/não)<span aria-hidden="true"></span></div>
    </section>
    <div class="ficha-manual-assinaturas ficha-manual-campos">
        <div class="ficha-manual-campo"><span aria-hidden="true"></span>Assinatura do responsável</div>
        <div class="ficha-manual-campo"><span aria-hidden="true"></span>Assinatura da escola</div>
    </div>
@endsection
