<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#01373E">
    <title>@yield('title') | Astuti Gestão Escolar</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/astuti.css') }}?v={{ filemtime(public_path('css/astuti.css')) }}">
</head>
<body>
<div class="acesso">
    <section class="acesso-lado" aria-label="Astuti Gestão Escolar">
        <x-astuti-marca />
        <div>
            <p class="acesso-frase">Cada pessoa com a sua própria conta e a sua própria senha.</p>
            <p class="acesso-apoio">A senha é só sua. Ninguém da Secretaria ou da equipe técnica pede a sua senha.</p>
        </div>
    </section>
    <main class="acesso-form">
        <div class="acesso-caixa">
            <x-astuti-marca class="acesso-marca-movel" />
            @yield('content')
        </div>
    </main>
</div>
</body>
</html>
