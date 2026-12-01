@extends('layouts.municipal')

@section('title', 'Justificativas de falta - rede')

@section('content')
    <div class="folha-titulo"><div><span class="contexto">Rede municipal</span><h1>Justificativas de falta</h1><p>Somente contagens por escola e situação. Nenhum protocolo ou aluno identificado.</p></div></div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Resumo da rede</h2></div>
        <div class="rolagem"><table class="tabela">
            <thead><tr><th scope="col">Escola</th><th scope="col">Situação</th><th scope="col">Protocolos</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr><td>{{ $row->school }}</td><td>{{ \App\Attendance\AbsenceJustifications::STATES[$row->status] ?? 'A conferir' }}</td><td>{{ $row->total }}</td></tr>
                @empty
                    <tr><td colspan="3">Nenhum protocolo registrado.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </section>
@endsection
