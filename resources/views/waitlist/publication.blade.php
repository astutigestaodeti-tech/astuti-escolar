@extends('layouts.documento')

@section('title', 'Lista de espera da educação infantil')
@section('documento-classe', 'lista-espera-publicacao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/lista-espera.css') }}?v={{ filemtime(public_path('css/lista-espera.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'portrait';
    $voltarDocumento = route('waitlist.index', ['municipio' => $municipality->slug]);
    $identificacaoDocumento = array_filter([
        'Ano de ingresso' => $year,
        'Escola' => $schoolName,
        'Etapa' => $stageName,
        'Situação em' => now('America/Sao_Paulo')->format('d/m/Y'),
    ]);
    $publicos = array_filter($criteria, fn (array $c): bool => ! $c['sigiloso']);
    $temSigiloso = count($publicos) < count($criteria);
@endphp

@section('content')
    <p>Esta é a lista de espera por vaga na educação infantil da rede municipal, por escola e por etapa, na ordem de colocação. Ela é publicada em cumprimento à LDB (Lei 9.394/1996, art. 5º, § 1º, IV) e à Lei 14.851/2024, art. 3º, § 2º. Para proteger as crianças, a lista mostra o número do protocolo e o nome do responsável legal, nunca o nome da criança.</p>

    @forelse ($groups as $chave => $linhas)
        @php
            [$nomeEscola, $etapa] = explode('|', $chave, 2);
        @endphp
        <section class="lista-publicada-grupo">
            <h2>{{ $nomeEscola }} - {{ $stages[$etapa] ?? $etapa }}</h2>
            <table class="tabela-documento">
                <thead><tr><th scope="col" class="numero">Posição</th><th scope="col">Protocolo</th><th scope="col">Responsável legal</th><th scope="col">Data do pedido</th></tr></thead>
                <tbody>
                    @foreach ($linhas as $linha)
                        <tr>
                            <td class="numero">{{ $linha->queue_position ?? '-' }}º</td>
                            <td>{{ $linha->protocol }}</td>
                            <td>{{ $linha->guardian_name }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($linha->requested_at)->timezone('America/Sao_Paulo')->format('d/m/Y') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @empty
        <p class="vazio">Não há pedidos em espera com estes filtros.</p>
    @endforelse

    <section class="lista-publicada-criterios">
        <h2>Critérios de prioridade</h2>
        <p>A ordem segue a data do pedido. Dentro de cada etapa, os pedidos com prioridade vêm antes, conforme os critérios abaixo, definidos pelo Município (Lei 14.851/2024, art. 3º, § 3º).</p>
        <ul>
            @foreach ($publicos as $criterio)
                <li><strong>{{ $criterio['rotulo'] }}:</strong> {{ $criterio['base_legal'] }}</li>
            @endforeach
        </ul>
        @if ($temSigiloso)
            <p>Alguns critérios são sigilosos por lei, como a proteção da mulher em situação de violência doméstica (Lei 11.340/2006, art. 9º, § 8º), e por isso não aparecem nesta lista. Quem quiser conferir a própria posição pode procurar a Secretaria Municipal de Educação.</p>
        @endif
    </section>
@endsection
