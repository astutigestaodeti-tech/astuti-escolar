@extends($imprimir ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Justificativas de falta na rede')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $slug = $municipality->slug;
    $data = fn (string $d): string => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
    if ($imprimir) {
        $orientacaoDocumento = 'portrait';
        $voltarDocumento = route('justifications.network', ['municipio' => $slug, 'de' => $from, 'ate' => $to]);
        $identificacaoDocumento = ['Período de recebimento' => $data($from).' a '.$data($to), 'Situação em' => now('America/Sao_Paulo')->format('d/m/Y')];
    }
    $soma = fn (string $campo): int => (int) $bySchool->sum($campo);
@endphp

@section('content')
    @unless ($imprimir)
        <div class="folha-titulo">
            <div><span class="contexto">Rede municipal</span><h1>Justificativas de falta</h1><p>Atestados e declarações recebidos pelas escolas, por situação. Só números: nenhum aluno, protocolo ou motivo aparece aqui.</p></div>
            <div class="acoes-titulo"><a class="botao secundario" href="{{ route('justifications.network', ['municipio' => $slug, 'de' => $from, 'ate' => $to, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a></div>
        </div>
        @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
        <form class="barra-filtros folha" method="GET" action="{{ route('justifications.network', ['municipio' => $slug]) }}" aria-label="Período">
            <div class="barra-filtros-campo"><label class="rotulo" for="just-de">Recebidas de</label><input class="entrada" id="just-de" type="date" name="de" value="{{ $from }}"></div>
            <div class="barra-filtros-campo"><label class="rotulo" for="just-ate">Até</label><input class="entrada" id="just-ate" type="date" name="ate" value="{{ $to }}"></div>
            <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
        </form>
    @endunless

    <div class="relatorio-corpo">
        <ul class="relatorio-resumo" aria-label="Resumo do período">
            <li class="tom-neutro"><span class="valor">{{ $soma('total') }}</span><span>Recebidas no período</span></li>
            <li class="tom-ouro"><span class="valor">{{ $soma('received') }}</span><span>A conferir</span></li>
            <li class="tom-verde"><span class="valor">{{ $soma('confirmed') }}</span><span>Conferidas</span></li>
            <li class="tom-vermelho"><span class="valor">{{ $soma('refused') }}</span><span>Recusadas ou revogadas</span></li>
            <li class="tom-azul"><span class="valor">{{ $soma('dias') }}</span><span>Dias justificados</span></li>
        </ul>
        <section aria-labelledby="just-escolas">
            <h2 id="just-escolas">Por escola</h2>
            @if ($bySchool->isEmpty())
                <p class="vazio">Nenhuma justificativa recebida de {{ $data($from) }} a {{ $data($to) }}. As escolas registram atestados na ficha do aluno, em Justificativas de falta.</p>
            @else
                <div class="rolagem">
                    <table class="tabela relatorio-tabela">
                        <thead><tr><th scope="col">Escola</th><th scope="col" class="numero">A conferir</th><th scope="col" class="numero">Conferidas</th><th scope="col" class="numero">Recusadas</th><th scope="col" class="numero">Total</th><th scope="col" class="numero">Dias justificados</th></tr></thead>
                        <tbody>
                            @foreach ($bySchool as $escola => $c)
                                <tr><th scope="row">{{ $escola }}</th><td class="numero">{{ $c['received'] }}</td><td class="numero">{{ $c['confirmed'] }}</td><td class="numero">{{ $c['refused'] }}</td><td class="numero"><strong>{{ $c['total'] }}</strong></td><td class="numero">{{ $c['dias'] }}</td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><th scope="row">Total da rede</th><td class="numero">{{ $soma('received') }}</td><td class="numero">{{ $soma('confirmed') }}</td><td class="numero">{{ $soma('refused') }}</td><td class="numero">{{ $soma('total') }}</td><td class="numero">{{ $soma('dias') }}</td></tr></tfoot>
                    </table>
                </div>
                @if ($soma('received') > 0)<p>As que estão "a conferir" esperam a escola olhar o documento e confirmar ou recusar.</p>@endif
            @endif
        </section>
    </div>
@endsection
