@extends('accounts.access-shell')

@section('title', $primeiro ? 'Primeiro acesso' : 'Nova senha')

@section('content')
    <h1>{{ $primeiro ? 'Primeiro acesso' : 'Criar nova senha' }}</h1>
    <p>Conta de <strong>{{ $nome }}</strong> ({{ $email }}). Se não for você, feche esta página.</p>

    @if ($errors->any())
        <div class="erro" role="alert"><x-icon name="alerta" :size="18" /><span>{{ $errors->first() }}</span></div>
    @endif

    <form method="POST" action="{{ route('account-access.store', ['codigo' => $codigo]) }}">
        @csrf
        <input type="text" name="username" value="{{ $email }}" autocomplete="username" hidden readonly>
        <label class="rotulo" for="password">Nova senha</label>
        <input class="entrada" id="password" name="password" type="password" autocomplete="new-password" required minlength="12" maxlength="128" aria-describedby="regra-senha">
        <p class="texto-ajuda" id="regra-senha">Pelo menos 12 caracteres, sem o seu nome nem o seu e-mail. Uma frase curta com números funciona bem.</p>
        <label class="rotulo" for="password_confirmation">Repita a nova senha</label>
        <input class="entrada" id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required maxlength="128">
        <button class="botao" type="submit">Salvar senha</button>
    </form>
    <p class="acesso-rodape">Depois de salvar, entre com o e-mail e a nova senha. @if (\App\Security\SegundoFator::exigido()){{ $primeiro ? 'No primeiro acesso o sistema pede para ativar o segundo fator no celular.' : 'O segundo fator continua o mesmo.' }}@endif</p>
@endsection
