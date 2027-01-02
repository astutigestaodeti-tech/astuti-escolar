@extends('layouts.municipal')

@section('title', 'Sistema Presença')
@section('body-class', 'pagina-presenca')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/sistema-presenca.css') }}?v={{ filemtime(public_path('css/sistema-presenca.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('network.panel.index', ['municipio' => $municipality->slug]) }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Sistema Presença</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Bolsa Família {{ $ano?->year ?? 'sem ano letivo' }} · {{ $reference->label() }}</span>
            <h1>Sistema Presença</h1>
            <p>Frequência mensal de todos os alunos de 4 a 17 anos, para o lançamento no sistema do MEC. Mínimo de 60% de 4 a 5 anos e de 75% de 6 a 17 anos.</p>
        </div>
    </div>

    <section class="folha" aria-labelledby="titulo-conferencia-presenca">
        <div class="folha-corpo">
            <h2 id="titulo-conferencia-presenca">Conferência para digitação humana</h2>
            <p>Consulte a frequência mensal com verificação de calendário e cobertura. O controle local existente permanece abaixo.</p>
            <a class="botao secundario" href="{{ route('presence.conference', ['municipio' => $municipality->slug, 'exercicio' => $ano?->year, 'periodo' => $periodo]) }}">Abrir conferência do Presença</a>
            <a class="botao secundario" href="{{ route('presence.report', ['municipio' => $municipality->slug, 'exercicio' => $ano?->year, 'periodo' => $periodo]) }}">Relatório por período</a>
        </div>
    </section>
    <div class="nota" role="note">
        <x-icon name="info" :size="18" />
        <p>O Astuti não guarda quem recebe o Bolsa Família nem o motivo da baixa frequência. A lista de beneficiários e o registro do motivo ficam no próprio Sistema Presença; aqui o operador vê a frequência e marca o que já lançou. O controle local não é recibo do MEC.</p>
    </div>

    <section class="folha" aria-labelledby="titulo-rede">
        <div class="folha-cabecalho"><div><h2 id="titulo-rede">{{ \App\Attendance\SistemaPresenca::rotulo($periodo) }}</h2><p>Por escola. Abra a escola para a lista nominal. Um transferido pode aparecer em duas escolas; o total da rede conta cada aluno uma vez.</p></div></div>
            <form class="busca busca-matriculas" method="GET" action="{{ route('presence.network', ['municipio' => $municipality->slug]) }}">
                <div class="filtro-ano">
                    <label class="sr-only" for="ano">Ano letivo</label>
                    <select id="ano" name="ano">
                        <option value="">Ano de referência</option>
                        @foreach ($years as $candidate)
                            <option value="{{ $candidate->id }}" @selected($ano?->id === $candidate->id)>{{ $candidate->year }} · {{ \App\Academics\SchoolYearReference::forYear($candidate)->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="filtro-ano">
                    <label class="sr-only" for="periodo">Período</label>
                    <select id="periodo" name="periodo">
                        @foreach (\App\Attendance\SistemaPresenca::PERIODOS as $numero => $meses)
                            <option value="{{ $numero }}" @selected($periodo === $numero)>{{ \App\Attendance\SistemaPresenca::rotulo($numero) }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="botao" type="submit">Consultar</button>
            </form>
        @if ($ano === null)
            <div class="vazio">Cadastre o ano letivo para apurar a frequência.</div>
        @else
            <div class="folha-corpo"><p><strong>{{ \App\Support\Plural::de($alunosUnicos, 'aluno', 'alunos') }} na rede.</strong> Presenças por mês: @foreach ($totaisMes as $mes => $dados) {{ ucfirst(\App\Attendance\SistemaPresenca::NOMES_DOS_MESES[$mes]) }}, {{ $dados['presencas'] }} de {{ $dados['marcas'] }} chamadas. @endforeach</p><p class="texto-ajuda">Cada dia de aula conta uma vez por aluno. Confira as pendências antes de enviar ao Presença: este número não é o percentual oficial.</p></div>
            <div class="rolagem">
                <table class="tabela">
                    <thead><tr><th scope="col">Escola</th><th scope="col">Alunos de 4 a 17 anos</th><th scope="col">Abaixo do mínimo</th><th scope="col">Mês sem frequência</th><th scope="col">Vínculo a conferir</th><th scope="col">Marcados localmente</th><th scope="col">Revisar lançamento</th></tr></thead>
                    <tbody>
                        @foreach ($resumo as $linha)
                            <tr>
                                <td><a href="{{ route('school.presence.index', ['municipio' => $municipality->slug, 'escola' => $linha['escola']->id, 'periodo' => $periodo, 'ano' => $ano->id]) }}">{{ $linha['escola']->name }}</a></td>
                                <td>{{ $linha['total'] }}</td>
                                <td>{{ $linha['abaixo'] }}</td>
                                <td>{{ $linha['sem'] }}</td>
                                <td>{{ $linha['pendentes'] }}</td>
                                <td>{{ $linha['lancados'] }} de {{ $linha['total'] }}</td>
                                <td>{{ $linha['revisar'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
