@extends('layouts.municipal')

@section('title', 'Consultar acervo digital')

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
    $origens = ['physical_scan' => 'Digitalização de original físico', 'digital_received' => 'Recebido digitalmente'];
    $estados = ['pending_review' => 'Aguardando conferência', 'confirmed' => 'Conferido', 'review_divergent' => 'Conferência divergente', 'superseded' => 'Substituído'];
    $integridade = ['available' => 'Disponível para verificação', 'preparing' => 'Em preparação', 'quarantined' => 'Em quarentena', 'unavailable' => 'Indisponível', 'integrity_mismatch' => 'Divergência de integridade', 'recovered' => 'Recuperado, entrega bloqueada'];
    $tipos = ['application/pdf' => 'PDF', 'image/jpeg' => 'JPEG', 'image/png' => 'PNG'];
@endphp

@section('trilha')
    <a href="{{ route('school.students.show', $params) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Acervo digital</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Histórico de escola anterior</span>
            <h1>Consultar acervo digital</h1>
            <p>{{ $student->full_name }} - {{ $school->name }}</p>
        </div>
        <a class="botao secundario" href="{{ route('school.students.show', $params) }}">Voltar à ficha</a>
    </div>
    <section class="folha" aria-labelledby="titulo-documentos">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-documentos">Documentos e versões</h2>
                <p>O acervo preserva os originais recebidos. A conferência humana é distinta da verificação de integridade.</p></div>
        </div>
        <div class="folha-corpo">
            <p class="texto-ajuda">Para abrir ou salvar um original, é necessária confirmação recente do segundo fator. O arquivo será verificado novamente antes de cada entrega.</p>
            @can('receiveArchive', [$school, $municipality])
                <p><a class="botao secundario" href="{{ route('school.students.archive.create', $params) }}">Receber histórico anterior</a></p>
            @endcan
            @if ($documentos === [])
                <p>Nenhum documento recebido nesta escola para este aluno.</p>
            @endif
            @foreach ($documentos as $documento)
                <h3 id="acervo-documento-{{ $loop->iteration }}">Documento {{ $loop->iteration }} - {{ $documento['estado'] === 'active' ? 'Ativo' : 'Arquivado' }}</h3>
                <div class="rolagem" role="region" aria-labelledby="acervo-documento-{{ $loop->iteration }}" tabindex="0">
                    <table class="tabela">
                        <caption>Versões do documento {{ $loop->iteration }}</caption>
                        <thead>
                            <tr><th scope="col">Versão</th><th scope="col">Recebimento</th><th scope="col">Origem</th><th scope="col">Conferência</th><th scope="col">Original</th><th scope="col">Tipo</th><th scope="col">Tamanho</th><th scope="col">Acesso</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($documento['versoes'] as $versao)
                                <tr>
                                    <th scope="row">{{ $versao['numero'] }}</th>
                                    <td>{{ \Illuminate\Support\Carbon::parse($versao['recebido'])->format('d/m/Y H:i') }}</td>
                                    <td>{{ $origens[$versao['origem']] ?? 'Não informado' }}</td>
                                    <td>{{ $estados[$versao['estado']] ?? 'Não informado' }}</td>
                                    <td>{{ $integridade[$versao['integridade']] ?? 'Indisponível' }}</td>
                                    <td>{{ $tipos[$versao['tipo']] ?? 'Não permitido' }}</td>
                                    <td>{{ number_format($versao['tamanho'], 0, ',', '.') }} bytes</td>
                                    <td>
                                        @if ($versao['abrir'])
                                            @php
                                                $urlOriginal = route('school.students.archive.original', [...$params, 'versao' => $versao['id']]);
                                                $extensao = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$versao['tipo']];
                                            @endphp
                                            <a href="{{ $urlOriginal }}" aria-label="Abrir original da versão {{ $versao['numero'] }} do documento {{ $loop->parent->iteration }}">Abrir</a>
                                            <a href="{{ $urlOriginal }}" download="historico-anterior-v{{ $versao['numero'] }}.{{ $extensao }}" aria-label="Baixar original da versão {{ $versao['numero'] }} do documento {{ $loop->parent->iteration }}">Baixar</a>
                                        @else
                                            Indisponível
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        </div>
    </section>
@endsection
