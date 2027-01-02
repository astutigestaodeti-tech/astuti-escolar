@extends('layouts.municipal')

@section('title', $conta ? 'Conta de '.$conta->name : 'Nova conta')

@php $base = ['municipio' => $municipality->slug]; @endphp

@section('trilha')
    <a href="{{ route('accounts.index', $base) }}">Usuários e permissões</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">{{ $conta ? $conta->name : 'Nova conta' }}</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Usuários e permissões</span>
            <h1>{{ $conta ? $conta->name : 'Nova conta' }}</h1>
            <p>{{ $conta ? $conta->email : 'Cada pessoa usa a própria conta, com o e-mail institucional dela.' }}</p>
        </div>
        <div class="acoes-titulo"><a class="botao secundario" href="{{ route('accounts.index', $base) }}">Voltar à lista</a></div>
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="erro" role="alert"><x-icon name="alerta" :size="18" /><span>{{ $errors->first() }}</span></div>
    @endif

    <form method="POST" action="{{ $conta ? route('accounts.update', [...$base, 'usuario' => $conta->id]) : route('accounts.store', $base) }}" class="folha formulario-contas">
        @csrf
        <div class="folha-cabecalho"><div><h2>Dados da conta</h2></div></div>
        <div class="folha-corpo">
            <label class="rotulo" for="nome">Nome completo</label>
            <input class="entrada" id="nome" name="nome" maxlength="160" required value="{{ old('nome', $conta?->name) }}" @disabled(! $exclusiva || ! $cuida)>
            @if ($exclusiva && ! $cuida)
                <input type="hidden" name="nome" value="{{ $conta->name }}">
                <p class="texto-ajuda">Esta conta tem papéis fora das suas escolas. O nome é trocado pela Secretaria de Educação.</p>
            @endif
            @unless ($exclusiva)
                <input type="hidden" name="nome" value="{{ $conta->name }}">
                <p class="texto-ajuda">Esta conta também é usada em outra Prefeitura. O nome e a senha são trocados pela equipe técnica.</p>
            @endunless
            @unless ($conta)
                <label class="rotulo" for="email">E-mail institucional</label>
                <input class="entrada" id="email" name="email" type="email" maxlength="160" required autocapitalize="none" spellcheck="false" value="{{ old('email') }}">
                <p class="texto-ajuda">Para professor, use o mesmo e-mail do cadastro de servidor da escola: é ele que liga a conta às turmas.</p>
            @endunless
        </div>

        <div class="folha-cabecalho"><div><h2>Papéis</h2><p>Marque os papéis desta pessoa. Nos papéis por escola, escolha as escolas que ela enxerga.</p></div></div>
        <div class="folha-corpo">
            @unless ($autoridade['rede'])
                <p class="texto-ajuda">Você cuida dos papéis de secretaria, coordenação e professor nas escolas que dirige. Os outros papéis e escolas ficam com a Secretaria de Educação.</p>
            @endunless
            @foreach (collect(\App\Accounts\PapeisDeAcesso::ATRIBUIVEIS)->only($autoridade['papeis']) as $papel => [$rotulo, $alcance, $orientacao])
                @php
                    $atual = $papeisAtuais[$papel] ?? null;
                    $marcado = old("papeis.$papel.ativo", $atual['ativo'] ?? false);
                    $escolasMarcadas = old("papeis.$papel.escolas", $atual['escolas'] ?? []);
                @endphp
                <fieldset class="papel-conta">
                    <legend>
                        <input type="hidden" name="papeis[{{ $papel }}][ativo]" value="0">
                        <label><input type="checkbox" name="papeis[{{ $papel }}][ativo]" value="1" @checked($marcado)> <strong>{{ $rotulo }}</strong></label>
                        @if ($atual && ! $atual['ativo']) <span class="texto-suave">(inativo)</span>@endif
                    </legend>
                    <p class="texto-ajuda">{{ $orientacao }}</p>
                    @if ($alcance === 'escola')
                        <div class="papel-escolas">
                            @foreach ($escolas as $escola)
                                <label><input type="checkbox" name="papeis[{{ $papel }}][escolas][]" value="{{ $escola->id }}" @checked(in_array($escola->id, $escolasMarcadas, true))> {{ $escola->name }}</label>
                            @endforeach
                        </div>
                    @endif
                </fieldset>
            @endforeach
            @foreach (collect($papeisAtuais)->except($autoridade['papeis']) as $outro)
                <p class="texto-ajuda"><strong>{{ $outro['rotulo'] }}</strong>{{ $outro['ativo'] ? '' : ' (inativo)' }}: {{ isset(\App\Accounts\PapeisDeAcesso::SOMENTE_CONSULTA[$outro['papel']]) ? 'concedido pela equipe técnica' : 'cuidado pela Secretaria de Educação' }}.</p>
            @endforeach
            @unless ($autoridade['rede'])
                @foreach (collect($papeisAtuais)->only($autoridade['papeis']) as $meu)
                    @php $outrasEscolas = collect($meu['escolas'])->diff($autoridade['escolas'])->map(fn ($id) => $todasEscolas->firstWhere('id', $id)?->name ?? 'escola inativa'); @endphp
                    @if ($outrasEscolas->isNotEmpty())
                        <p class="texto-ajuda">{{ $meu['rotulo'] }} também em {{ $outrasEscolas->sort()->implode(', ') }}: fica com a Secretaria de Educação.</p>
                    @endif
                @endforeach
            @endunless
            <div class="formulario-acoes"><button class="botao primario" type="submit">Salvar conta</button></div>
        </div>
    </form>

    @if ($conta)
        <section class="folha" aria-labelledby="titulo-acesso">
            <div class="folha-cabecalho"><div><h2 id="titulo-acesso">Primeiro acesso ou nova senha</h2>
                <p>Gere um link e entregue à pessoa. Ela cria a própria senha; ninguém mais fica sabendo. O link vale uma vez, por 72 horas, e o anterior deixa de valer.</p></div></div>
            <div class="folha-corpo">
                @if ($conta->id === auth()->id())
                    <p class="texto-ajuda">Para a sua própria conta, peça o link a outra pessoa da gestão municipal.</p>
                @elseif (! $cuida)
                    <p class="texto-ajuda">Esta conta tem papéis fora das suas escolas. O link é gerado pela Secretaria de Educação.</p>
                @elseif (! $exclusiva)
                    <p class="texto-ajuda">Esta conta também é usada em outra Prefeitura. O link é gerado pela equipe técnica.</p>
                @else
                    <form method="POST" action="{{ route('accounts.link', [...$base, 'usuario' => $conta->id]) }}">
                        @csrf
                        <button class="botao secundario" type="submit">Gerar link de acesso</button>
                    </form>
                @endif
            </div>
        </section>
    @endif
@endsection
