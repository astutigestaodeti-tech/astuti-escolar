@extends($imprimir ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Relatórios da lista de espera')
@section('body-class', 'pagina-lista-espera pagina-lista-espera-relatorios')
@section('documento-classe', 'lista-espera-relatorios-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/lista-espera.css') }}?v={{ filemtime(public_path('css/lista-espera.css')) }}">
@endpush

@php
    $slug = $municipality->slug;
    $consulta = array_filter(['ano' => $year, 'escola' => $filters['escola'] ?? null, 'etapa' => $filters['etapa'] ?? null]);
    if ($imprimir) {
        $orientacaoDocumento = 'portrait';
        $voltarDocumento = route('waitlist.reports', ['municipio' => $slug, ...$consulta]);
        $identificacaoDocumento = array_filter([
            'Ano de ingresso' => $year,
            'Escola de 1ª opção' => isset($filters['escola']) ? $schools->firstWhere('id', $filters['escola'])?->name : 'Todas',
            'Etapa' => isset($filters['etapa']) ? $stages[$filters['etapa']] : 'Todas',
            'Situação em' => now('America/Sao_Paulo')->format('d/m/Y'),
        ]);
    }
    $somaDemanda = fn (string $campo): int => (int) $demanda->sum($campo);
    $totalDesist = (int) $desistencias->sum('quantidade');
@endphp

@section('trilha')
    <a href="{{ route('waitlist.index', ['municipio' => $slug]) }}">Lista de espera</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Relatórios</span>
@endsection

@section('content')
    @unless ($imprimir)
        <div class="folha-titulo">
            <div>
                <span class="contexto">Educação infantil</span>
                <h1>Relatórios da lista de espera</h1>
                <p>Números da fila por escola e etapa, tempo de espera, convocações, desistências e o levantamento anual da demanda por creche. Sem nomes de crianças ou responsáveis.</p>
            </div>
            <div class="acoes-titulo">
                <a class="botao secundario" href="{{ route('waitlist.reports', ['municipio' => $slug, ...$consulta, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a>
            </div>
        </div>
        <form class="barra-filtros folha" method="GET" action="{{ route('waitlist.reports', ['municipio' => $slug]) }}" aria-label="Filtros dos relatórios">
            <div class="barra-filtros-campo">
                <label class="rotulo" for="rel-ano">Ano de ingresso</label>
                <input class="entrada" id="rel-ano" type="number" name="ano" min="2020" max="2100" value="{{ $year }}">
            </div>
            <div class="barra-filtros-campo largo">
                <label class="rotulo" for="rel-escola">Escola de 1ª opção</label>
                <select class="entrada" id="rel-escola" name="escola">
                    <option value="">Todas</option>
                    @foreach ($schools as $school)<option value="{{ $school->id }}" @selected(($filters['escola'] ?? '') === $school->id)>{{ $school->name }}</option>@endforeach
                </select>
            </div>
            <div class="barra-filtros-campo">
                <label class="rotulo" for="rel-etapa">Etapa</label>
                <select class="entrada" id="rel-etapa" name="etapa">
                    <option value="">Todas</option>
                    @foreach ($stages as $chave => $rotulo)<option value="{{ $chave }}" @selected(($filters['etapa'] ?? '') === $chave)>{{ $rotulo }}</option>@endforeach
                </select>
            </div>
            <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
        </form>
    @endunless

    <div class="lista-espera-relatorios">
        <p>Cada pedido é contado uma vez, pela escola de 1ª opção. Ano de ingresso {{ $year }}.</p>

        <ul class="lista-espera-resumo">
            <li class="tom-ouro"><span class="valor">{{ $somaDemanda('aguardando') }}</span><span>Aguardando vaga</span></li>
            <li class="tom-azul"><span class="valor">{{ $somaDemanda('convocado') }}</span><span>Convocados</span></li>
            <li class="tom-verde"><span class="valor">{{ $somaDemanda('atendido') }}</span><span>Atendidos</span></li>
            <li class="tom-neutro"><span class="valor">{{ $somaDemanda('desistiu') }}</span><span>Desistências</span></li>
        </ul>

        <section aria-labelledby="rel-demanda">
            <h2 id="rel-demanda">Demanda por escola e etapa</h2>
            @if ($demanda->isEmpty())
                <p class="vazio">Nenhum pedido com estes filtros.</p>
            @else
                <div class="rolagem">
                    <table class="tabela lista-espera-relatorio-tabela">
                        <thead><tr><th scope="col">Escola</th><th scope="col">Etapa</th><th scope="col" class="numero">Aguardando</th><th scope="col" class="numero">Convocados</th><th scope="col" class="numero">Atendidos</th><th scope="col" class="numero">Desistências</th><th scope="col" class="numero">Total</th></tr></thead>
                        <tbody>
                            @foreach ($demanda as $linha)
                                <tr><th scope="row">{{ $linha->escola }}</th><td>{{ $stages[$linha->etapa] ?? $linha->etapa }}</td><td class="numero">{{ $linha->aguardando }}</td><td class="numero">{{ $linha->convocado }}</td><td class="numero">{{ $linha->atendido }}</td><td class="numero">{{ $linha->desistiu }}</td><td class="numero"><strong>{{ $linha->total }}</strong></td></tr>
                            @endforeach
                        </tbody>
                        <tfoot><tr><th scope="row" colspan="2">Total</th><td class="numero">{{ $somaDemanda('aguardando') }}</td><td class="numero">{{ $somaDemanda('convocado') }}</td><td class="numero">{{ $somaDemanda('atendido') }}</td><td class="numero">{{ $somaDemanda('desistiu') }}</td><td class="numero"><strong>{{ $somaDemanda('total') }}</strong></td></tr></tfoot>
                    </table>
                </div>
            @endif
        </section>

        <section aria-labelledby="rel-espera">
            <h2 id="rel-espera">Tempo de espera de quem ainda aguarda</h2>
            <div class="rolagem">
                <table class="tabela lista-espera-relatorio-tabela">
                    <thead><tr><th scope="col">Etapa</th><th scope="col" class="numero">Aguardando</th><th scope="col" class="numero">Média de dias</th><th scope="col" class="numero">Maior espera (dias)</th><th scope="col" class="numero">Mais de 90 dias</th></tr></thead>
                    <tbody>
                        @foreach ($stages as $chave => $rotulo)
                            @php $e = $espera[$chave] ?? null; @endphp
                            <tr @class(['lista-espera-pre' => in_array($chave, \App\Models\Tenant\WaitlistRequest::PRESCHOOL_STAGES, true) && $e])><th scope="row">{{ $rotulo }}</th><td class="numero">{{ $e->quantidade ?? 0 }}</td><td class="numero">{{ $e ? (int) $e->media : '-' }}</td><td class="numero">{{ $e->maior ?? '-' }}</td><td class="numero {{ ($e->acima_90 ?? 0) > 0 ? 'espera-longa' : '' }}">{{ $e->acima_90 ?? 0 }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="texto-ajuda">Pré I e Pré II (4 e 5 anos) são obrigatórios (LDB, arts. 4º, I, e 6º): qualquer número acima de zero nessas linhas pede vaga com urgência.</p>
        </section>

        <section aria-labelledby="rel-convocacoes">
            <h2 id="rel-convocacoes">Convocações em aberto</h2>
            <p>{{ (int) ($convocacoes->total ?? 0) }} {{ (int) ($convocacoes->total ?? 0) === 1 ? 'família convocada aguarda' : 'famílias convocadas aguardam' }} comparecimento: {{ (int) ($convocacoes->no_prazo ?? 0) }} no prazo{{ (int) ($convocacoes->sem_prazo ?? 0) > 0 ? ', '.(int) $convocacoes->sem_prazo.' sem prazo registrado' : '' }} e <strong>{{ (int) ($convocacoes->vencidas ?? 0) }} com prazo vencido</strong>.</p>
            @if ((int) ($convocacoes->sem_prazo ?? 0) > 0)
                <p class="texto-ajuda">Convocação sem prazo registrado foi feita antes de o sistema guardar o prazo, ou veio de importação. Confira esses pedidos na lista de espera.</p>
            @endif
        </section>

        <section aria-labelledby="rel-desistencias">
            <h2 id="rel-desistencias">Desistências por motivo</h2>
            @if ($desistencias->isEmpty())
                <p class="vazio">Nenhuma desistência registrada.</p>
            @else
                <table class="tabela lista-espera-relatorio-tabela">
                    <thead><tr><th scope="col">Motivo</th><th scope="col" class="numero">Pedidos</th><th scope="col" class="numero">%</th></tr></thead>
                    <tbody>
                        @foreach ($desistencias as $linha)
                            <tr><th scope="row">{{ $withdrawalReasons[$linha->motivo] ?? 'Motivo não padronizado (antes desta versão)' }}</th><td class="numero">{{ $linha->quantidade }}</td><td class="numero">{{ number_format(100 * $linha->quantidade / max(1, $totalDesist), 0) }}%</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>

        <section aria-labelledby="rel-idade">
            <h2 id="rel-idade">Quem espera vaga, por idade</h2>
            <p>Idade na data de corte do ano de ingresso {{ $year }}. Conta cada criança uma vez, pela escola de 1ª opção.</p>
            @if ($porIdade->isEmpty())
                <p>Nenhuma criança esperando vaga com estes filtros.</p>
            @else
                <table class="tabela lista-espera-relatorio-tabela">
                    <thead><tr><th scope="col">Idade</th><th scope="col" class="numero">Crianças</th></tr></thead>
                    <tbody>
                        @foreach ($porIdade as $linha)
                            <tr><th scope="row">{{ (int) $linha->idade >= 6 ? '6 anos ou mais' : ((int) $linha->idade === 0 ? 'Menos de 1 ano' : $linha->idade.' '.((int) $linha->idade === 1 ? 'ano' : 'anos')) }}</th><td class="numero">{{ $linha->quantidade }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><th scope="row">Total</th><td class="numero">{{ (int) $porIdade->sum('quantidade') }}</td></tr></tfoot>
                </table>
            @endif
        </section>

        <section aria-labelledby="rel-bairro">
            <h2 id="rel-bairro">Quem espera vaga, por bairro</h2>
            <p>Bairro do endereço informado no pedido. Ajuda a ver onde falta vaga.</p>
            @if ($porBairro->isEmpty())
                <p>Nenhuma criança esperando vaga com estes filtros.</p>
            @else
                <table class="tabela lista-espera-relatorio-tabela">
                    <thead><tr><th scope="col">Bairro</th><th scope="col" class="numero">Crianças</th></tr></thead>
                    <tbody>
                        @foreach ($porBairro as $linha)
                            <tr><th scope="row">{{ $linha->bairro }}</th><td class="numero">{{ $linha->quantidade }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><th scope="row">Total</th><td class="numero">{{ (int) $porBairro->sum('quantidade') }}</td></tr></tfoot>
                </table>
            @endif
        </section>

        <section aria-labelledby="rel-levantamento">
            <h2 id="rel-levantamento">Levantamento anual da demanda por creche (0 a 3 anos)</h2>
            <p>Lei 14.851/2024, art. 2º: o município faz o levantamento anual da demanda manifesta por creche. Os números abaixo vêm dos pedidos da lista de espera do ano de ingresso {{ $year }}.</p>
            <table class="tabela lista-espera-relatorio-tabela">
                <thead><tr><th scope="col">Etapa</th><th scope="col" class="numero">Demanda manifesta</th><th scope="col" class="numero">Atendida</th><th scope="col" class="numero">Não atendida</th></tr></thead>
                <tbody>
                    @foreach ($creche as $chave)
                        @php $l = $levantamento[$chave] ?? null; @endphp
                        <tr><th scope="row">{{ $stages[$chave] }}</th><td class="numero">{{ $l->manifestada ?? 0 }}</td><td class="numero">{{ $l->atendida ?? 0 }}</td><td class="numero">{{ $l->nao_atendida ?? 0 }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><th scope="row">Total</th><td class="numero">{{ (int) $levantamento->sum('manifestada') }}</td><td class="numero">{{ (int) $levantamento->sum('atendida') }}</td><td class="numero">{{ (int) $levantamento->sum('nao_atendida') }}</td></tr></tfoot>
            </table>
        </section>
    </div>
@endsection
