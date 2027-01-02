@extends('layouts.municipal')

@section('title', 'Primeira infância')

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Educação infantil e Assistência Social</span>
            <h1>Primeira infância</h1>
            <p>Encaminhamentos do Cadastro Único para conferência educacional de crianças de 0 a 5 anos.</p>
        </div>
        @if ($configured)
            <a class="botao" href="{{ route('primeira-infancia.create', ['municipio' => $municipality->slug]) }}">{{ $role === 'education' ? 'Registrar lote recebido' : 'Novo lote' }}</a>
        @endif
    </div>
    @if (! $configured)
        {{-- AU-019: diz quem configura e o que falta, já que não há tela de configuração nesta versão. --}}
        <section class="folha"><div class="folha-corpo">
            <p role="note"><strong>Configuração municipal pendente.</strong> Antes de enviar ou registrar fichas, é preciso definir os prazos de devolutiva, a data de corte da idade e o tempo de guarda das fichas.</p>
            <p>{{ $role === 'education' ? 'A Secretaria de Educação informa esses dados' : 'A Secretaria de Educação do município informa esses dados' }} e a equipe técnica do Astuti Gestão Escolar grava a configuração no servidor. Depois disso, o botão {{ $role === 'education' ? 'Registrar lote recebido' : 'Novo lote' }} aparece nesta tela.</p>
            @if (app(\App\Developer\AgentAccess::class)->allows(auth()->user()))
                <p class="texto-ajuda">Equipe técnica: comando <code>php artisan astuti:primeira-infancia-politica</code> (confira as opções com <code>--help</code>).</p>
            @endif
        </div></section>
    @endif
    @if ($dashboard !== null)
        @include('primeira-infancia.dashboard')
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Lotes de encaminhamento</h2><p>Uma criança sem correspondência no sistema continua em situação a verificar. O CadÚnico não concede prioridade automática na fila.</p></div></div>
        @if ($batches->isEmpty())
            <div class="folha-corpo"><p>Nenhum lote encaminhado.</p></div>
        @else
            <div class="rolagem">
                <table class="tabela">
                    <thead><tr><th>Mês de referência</th><th>Envio / recebimento</th><th>Fichas registradas</th><th>Origem</th><th>Prazo de devolutiva</th><th>Detalhes</th></tr></thead>
                    <tbody>
                        @foreach ($batches as $batch)
                            <tr>
                                <td>{{ \Carbon\Carbon::parse($batch->reference_month)->format('m/Y') }}</td>
                                <td>{{ \Carbon\Carbon::parse($batch->received_on ?? $batch->sent_on)->format('d/m/Y') }}</td>
                                <td>{{ $batch->quantity }}</td>
                                <td>{{ $batch->entry_role === 'education' ? \App\PrimeiraInfancia\Intake::RECEIPT_METHODS[$batch->receipt_method] : 'CadÚnico' }} / {{ $batch->source === 'csv' ? 'CSV' : 'Digitação' }}</td>
                                <td>{{ \Carbon\Carbon::parse($batch->feedback_due)->format('d/m/Y') }}</td>
                                <td><a href="{{ route('primeira-infancia.batch', ['municipio' => $municipality->slug, 'lote' => $batch->id]) }}">Abrir lote</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="folha-corpo">@include('primeira-infancia.pagination', ['pages' => $batches])</div>
        @endif
    </section>
@endsection
