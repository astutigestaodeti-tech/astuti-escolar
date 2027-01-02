@extends('accounts.access-shell')

@section('title', 'Link sem validade')

@section('content')
    <h1>Este link não vale mais</h1>
    <p>O link de acesso vale uma única vez, por 72 horas. Ele pode ter sido usado, trocado por outro mais novo ou vencido.</p>
    <p>Peça um novo link à gestão da Secretaria Municipal de Educação.</p>
    <p class="acesso-rodape"><a href="{{ route('login') }}">Ir para a tela de entrada</a></p>
@endsection
