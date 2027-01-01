@extends('layouts.documento')

@section('title', 'Dados da Prefeitura')
@section('documento-classe', 'impressao-dados-prefeitura')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/dados-prefeitura.css') }}?v={{ filemtime(public_path('css/dados-prefeitura.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'portrait';
    $voltarDocumento = route('institution.edit', ['municipio' => $municipality->slug]);
    $identificacaoDocumento = ['Situação em' => now('America/Sao_Paulo')->format('d/m/Y')];
    $valor = fn (?string $texto): string => filled($texto) ? $texto : 'Não informado';
    $linhas = [
        'Identificação' => [
            'Prefeitura' => $municipality->legal_name,
            'Órgão que emite os documentos' => $perfil->department_name,
            'CNPJ' => $perfil->formattedCnpj(),
            'Código IBGE do município' => $perfil->ibge_code,
            'Brasão' => $brasaoEnviado ? 'Enviado pela gestão (no cabeçalho desta folha)' : 'Da instalação (no cabeçalho desta folha)',
        ],
        'Prefeito(a)' => [
            'Nome' => $perfil->mayor_name,
            'Cargo' => $perfil->mayor_title,
        ],
        'Contato' => [
            'Telefone' => $perfil->formattedPhone(),
            'E-mail' => $perfil->email,
            'Site' => $perfil->displayWebsite(),
        ],
        'Endereço da Secretaria' => [
            'Endereço' => $perfil->addressLine(),
        ],
        'Assinatura da Secretaria' => [
            'Nome' => $perfil->secretary_name,
            'Cargo' => $perfil->secretary_title,
        ],
    ];
@endphp

@section('content')
    <p>Dados cadastrados em Dados da Prefeitura. Eles formam o timbre e o rodapé de todos os documentos que o sistema emite.</p>
    @foreach ($linhas as $grupo => $campos)
        <table class="dados-prefeitura-tabela">
            <caption>{{ $grupo }}</caption>
            <tbody>
                @foreach ($campos as $rotulo => $texto)
                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valor($texto) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endforeach
@endsection
