@extends('layouts.documento')

@section('title', 'Agenda diária do AEE')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.aee.daily', ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $day, 'page' => $currentPage]);
    $identificacaoDocumento = ['Data' => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y')];
    $orientacaoDocumento = 'landscape';
@endphp

@section('content')
    @if ($total === 0)
        <p class="vazio">Nenhuma oferta aplicável: nenhum estudante tem atendimento do AEE marcado para {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Para marcar, abra a ficha do estudante e use o botão do AEE.</p>
    @else
    <table class="apoio-tabela">
        <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Estudante</th><th scope="col">Horário</th><th scope="col">Espaço</th><th scope="col">Professor AEE</th><th scope="col">Resultado</th><th scope="col">Presença / cancelamento</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                @foreach ($row['sessions'] as $session)
                    <tr><td class="numero">{{ $loop->first ? $loop->parent->iteration : '' }}</td><td>{{ $loop->first ? $row['student'] : '' }}</td><td>{{ $session['time'] }}</td><td>{{ $session['space'] }}</td><td>{{ $session['teacher'] }}</td><td>{{ $session['state'] }}</td><td>{{ $session['presence'] ?? $session['reason'] ?? 'Não registrado' }}</td></tr>
                @endforeach
            @endforeach
        </tbody>
        <tfoot><tr><th scope="row" colspan="7">Total: {{ $total }} {{ $total === 1 ? 'estudante' : 'estudantes' }} com atendimento do AEE no dia.</th></tr></tfoot>
    </table>
    @endif
@endsection
