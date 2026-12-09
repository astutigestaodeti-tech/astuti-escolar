<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Orientações alimentares do dia</title>
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <script src="{{ asset('js/cozinha-operacional.js') }}?v={{ filemtime(public_path('js/cozinha-operacional.js')) }}" defer></script>
    @if (! $imprimir) @include('navigation.assets') @endif
</head>
<body class="cozinha-operacional {{ $imprimir ? 'cozinha-impressao' : 'cozinha-consulta' }}">
<main class="cozinha-pagina" data-cozinha-expira="{{ $seconds }}">
    @if (! $imprimir) @include('navigation.compact') @endif
    <nav class="cozinha-acoes" aria-label="Ações da consulta">
        <a href="{{ $url }}">Atualizar consulta</a>
        @if ($imprimir === false)<a href="{{ route('school.meals.versioned.index', ['municipio' => request()->route('municipio'), 'escola' => request()->route('escola')]) }}">Cardápio do dia</a>@endif
        @if ($imprimir)
            <button type="button" data-cozinha-print>Imprimir A4</button>
        @else
            <a href="{{ $url }}?imprimir=1">Impressão A4 do dia</a>
        @endif
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">Sair</button>
        </form>
    </nav>
    <p class="cozinha-expirada" data-cozinha-aviso hidden>Confirmação de segurança expirada. Atualize a consulta e confirme o segundo fator.</p>
    <p class="cozinha-so-impressao">Abra a opção de impressão A4 do dia para gerar uma consulta auditada.</p>
    <noscript><p>Ative JavaScript para consultar com bloqueio de exposição após o prazo de segurança.</p></noscript>
    <div data-cozinha-dados hidden>
        <header>
            <h1>Orientações alimentares do dia</h1>
            <p><strong>{{ $consulta['escola'] }}</strong></p>
            <p>Consulta emitida em {{ $consulta['emitido'] }}. Uso restrito à equipe autorizada.</p>
        </header>
        <section class="folha">
            <div class="folha-corpo">
                <p><strong>Esta lista vale somente para o dia da emissão.</strong> Atualize a consulta se houver mudança.</p>
                <p>A ausência de um estudante nesta lista não significa ausência de restrição alimentar. Em caso de dúvida, consulte a direção e a nutricionista responsável.</p>
                <p>Recolha e descarte a folha de forma segura após o uso.</p>
            </div>
        </section>
        @forelse ($consulta['alunos'] as $aluno)
            <section class="folha cozinha-aluno">
                <div class="folha-corpo">
                    <h2>{{ $aluno['nome'] }}</h2>
                    <p><strong>Turma:</strong> {{ $aluno['turma'] }}</p>
                    @if ($aluno['identificacao_ambigua'])
                        <p class="cozinha-alerta">Atenção: identificação semelhante na turma. Confira a identificação do estudante.</p>
                    @endif
                    <ul>
                        @foreach ($aluno['itens'] as $item)
                            <li><strong>{{ $item['acao'] }}:</strong> {{ $item['rotulo'] }}</li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @empty
            <section class="folha"><div class="folha-corpo"><p>Nenhuma orientação alimentar confirmada e vigente disponível nesta consulta.</p></div></section>
        @endforelse
    </div>
</main>
</body>
</html>
