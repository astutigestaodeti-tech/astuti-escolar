@extends('layouts.municipal')

@section('title', 'Conferir encaminhamento')

@section('content')
    <div class="folha-titulo"><div><span class="contexto">Primeira infância</span><h1>Conferir encaminhamento</h1><p>Nenhuma ficha foi gravada. A prévia válida expira em 10 minutos.</p></div></div>
    @if ($errors !== [])
        <section class="folha">
            <div class="folha-cabecalho"><h2>Corrija antes de enviar</h2></div>
            <div class="folha-corpo" role="alert">
                @foreach ($errors as $number => $message)
                    <p>{{ $number > 0 ? 'Linha '.$number.': ' : '' }}{{ $message }}</p>
                @endforeach
                <p>Por proteção, os valores inválidos não são reproduzidos. Refaça a prévia depois da correção.</p>
            </div>
        </section>
    @endif
    @if ($duplicates !== [])
        <section class="folha">
            <div class="folha-cabecalho"><h2>Já encaminhadas - não serão cadastradas novamente</h2></div>
            <div class="folha-corpo">
                @foreach ($duplicates as $number => $messages)
                    @foreach ($messages as $message)
                        <p>Linha {{ $number }}: {{ $message }}</p>
                    @endforeach
                @endforeach
            </div>
        </section>
    @endif
    @if ($dates !== null)
        <section class="folha">
            <div class="folha-cabecalho"><h2>{{ \App\Support\Plural::de(count($rows), 'ficha nova conferida', 'fichas novas conferidas') }}</h2></div>
            <div class="folha-corpo">
                <p>{{ $role === 'education' ? 'Recebido em' : 'Enviado em' }} {{ \Carbon\Carbon::parse($dates['received_on'] ?? $dates['sent_on'])->format('d/m/Y') }}. @if ($dates['receipt_method']) Forma: {{ \App\PrimeiraInfancia\Intake::RECEIPT_METHODS[$dates['receipt_method']] }}. @endif</p>
                <p>Data de corte: {{ \Carbon\Carbon::parse($dates['cutoff_date'])->format('d/m/Y') }}. Devolutiva até {{ \Carbon\Carbon::parse($dates['feedback_due'])->format('d/m/Y') }}.</p>
                <p>Retenção até {{ \Carbon\Carbon::parse($dates['expires_on'])->format('d/m/Y') }}. O cruzamento não altera a situação escolar automaticamente.</p>
            </div>
            @if ($rows !== [])
                <div class="rolagem">
                    <table class="tabela">
                        <thead><tr><th>Linha</th><th>Criança</th><th>Nascimento</th><th>Faixa</th><th>Responsável</th><th>Telefone</th><th>Bairro / endereço</th><th>Situação</th><th>NIS</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $number => $row)
                                <tr>
                                    <td>{{ $number }}</td><td>{{ $row['nome_crianca'] }}</td>
                                    <td>{{ \Carbon\Carbon::parse($row['data_nascimento'])->format('d/m/Y') }}</td>
                                    <td>{{ $row['age_band'] === 'creche' ? 'Creche (0 a 3)' : 'Pré-escola (4 e 5)' }}</td>
                                    <td>{{ $row['responsavel'] ?: 'Não informado' }}</td><td>{{ $row['telefone'] ?: 'Não informado' }}</td>
                                    <td>{{ \App\PrimeiraInfancia\Intake::territoryLabel($row['territory']) }} / {{ $row['endereco'] }}</td><td>{{ \App\PrimeiraInfancia\Intake::REASONS[$row['situacao']] }} {{ $row['outra_situacao'] }}</td>
                                    <td>{{ $row['nis'] === '' ? 'Não informado' : 'Informado e validado' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <div class="folha-corpo">
                @if ($token !== null)
                    <form method="POST" action="{{ route('primeira-infancia.store', ['municipio' => $municipality->slug]) }}">
                        @csrf
                        <input type="hidden" name="preview_token" value="{{ $token }}">
                        <button type="submit" class="botao">{{ $role === 'education' ? 'Registrar lote recebido' : 'Encaminhar lote à Educação' }}</button>
                    </form>
                @elseif ($errors !== [])
                    <p>Corrija as linhas inválidas antes de registrar o lote.</p>
                @else
                    <p>Nenhuma ficha nova para registrar.</p>
                @endif
            </div>
        </section>
    @endif
    <a class="botao secundario" href="{{ route('primeira-infancia.create', ['municipio' => $municipality->slug]) }}">Voltar e corrigir</a>
@endsection
