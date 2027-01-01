<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Lista de espera da educação infantil | {{ $municipality->legal_name }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/astuti.css') }}?v={{ filemtime(public_path('css/astuti.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/lista-espera.css') }}?v={{ filemtime(public_path('css/lista-espera.css')) }}">
</head>
<body class="lista-espera-publica">
    <main class="folha lista-espera-publicacao" aria-labelledby="titulo-lista-publica">
        <div class="folha-cabecalho">
            <div>
                <span class="contexto">{{ $municipality->legal_name }} | {{ $profile->department_name ?: 'Secretaria Municipal de Educação' }}</span>
                <h1 id="titulo-lista-publica">Lista de espera por vaga na educação infantil</h1>
                <p>Ano de ingresso {{ $year }}. Situação em {{ now('America/Sao_Paulo')->format('d/m/Y \à\s H:i') }}.</p>
            </div>
        </div>
        <div class="folha-corpo">
            <p>Esta lista é publicada em cumprimento à LDB (Lei 9.394/1996, art. 5º, § 1º, IV) e à Lei 14.851/2024, art. 3º, § 2º. Ela mostra, por escola e por etapa, a ordem de colocação, o número do protocolo{{ $showGuardian ? ', o nome do responsável legal' : '' }}, o turno pedido e a data do pedido. Para proteger as crianças, não mostra o nome nem a data de nascimento da criança. Use o número do protocolo para encontrar o seu pedido.</p>
            <form class="lista-espera-publica-filtros" method="GET" action="{{ route('waitlist.public') }}">
                <label>Escola
                    <select class="entrada" name="escola">
                        <option value="">Todas</option>
                        @foreach ($schools as $school)<option value="{{ $school->id }}" @selected(($filters['escola'] ?? null) === $school->id)>{{ $school->name }}</option>@endforeach
                    </select>
                </label>
                <label>Etapa
                    <select class="entrada" name="etapa">
                        <option value="">Todas</option>
                        @foreach ($stages as $chave => $rotulo)<option value="{{ $chave }}" @selected(($filters['etapa'] ?? null) === $chave)>{{ $rotulo }}</option>@endforeach
                    </select>
                </label>
                <input type="hidden" name="ano" value="{{ $year }}">
                <button class="botao" type="submit">Mostrar</button>
            </form>
            @include('waitlist.partials.publication-list')
            @include('waitlist.partials.publication-criteria')
            @if ($profile->phone || $profile->email)
                <p class="lista-publicada-contato">Dúvidas: {{ $profile->department_name ?: 'Secretaria Municipal de Educação' }}@if ($profile->phone), telefone {{ $profile->phone }}@endif @if ($profile->email), e-mail {{ $profile->email }}@endif.</p>
            @endif
        </div>
    </main>
</body>
</html>
