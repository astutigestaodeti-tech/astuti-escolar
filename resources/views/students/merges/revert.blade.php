@extends('layouts.municipal')

@section('title', 'Desfazer unificação')

@section('content')
    <div class="folha-titulo">
        <div><h1>Desfazer unificação</h1><p>Os movimentos só podem ser desfeitos se o estado não tiver mudado.</p></div>
        <a class="botao secundario" href="{{ route('students.merges.index', ['municipio' => $municipality->slug]) }}">Voltar ao histórico</a>
    </div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Conferência da reversão</h2></div>
        <div class="folha-corpo">
            <p>Cadastro mantido: <strong>{{ $plan['kept']['full_name'] }}</strong></p>
            <p>Cadastro original: <strong>{{ $plan['merged']['full_name'] }}</strong></p>
            @foreach (array_merge($plan['blockers'], session('merge_errors', [])) as $message)
                <p role="alert">{{ $message }}</p>
            @endforeach
            @if ($plan['blockers'] === [])
                <form method="POST" action="{{ route('students.merges.revert', ['municipio' => $municipality->slug, 'unificacao' => $plan['record']->id]) }}" class="formulario">
                    @csrf
                    <div class="campo"><label for="motivo">Motivo da reversão (10 a 500 caracteres, sem dados pessoais ou clínicos)</label><textarea id="motivo" name="motivo" minlength="10" maxlength="500" required></textarea></div>
                    <button class="botao" type="submit">Desfazer unificação</button>
                </form>
            @else
                <p>Reversão indisponível. Nenhuma alteração será gravada.</p>
            @endif
        </div>
    </section>
@endsection
