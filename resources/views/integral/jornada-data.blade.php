@php
    $etapasJornada = \App\Equity\ProtecaoDeDivulgacao::ETAPAS_TEMPO_INTEGRAL;
    $estadosJornada = \App\Equity\ProtecaoDeDivulgacao::ESTADOS_TEMPO_INTEGRAL;
    $valorJornada = static fn (array $celula): string => $celula['valor'] === null ? 'Protegido' : number_format($celula['valor'], 0, ',', '.');
@endphp
<div class="integral-jornada-dados">
    <p><strong>Ano letivo {{ $jornada['ano'] }}. Referência: {{ \Illuminate\Support\Carbon::parse($jornada['corte'])->format('d/m/Y') }}.</strong> {{ $jornada['escopo'] === 'rede' ? 'Rede municipal' : 'Própria escola' }}.</p>
    <p>Integral comprovado: pelo menos 420 minutos em cada dia letivo informado. Jornada ofertada cadastrada, não frequência individual nem comprovação oficial de vagas. Inferido é apenas indicação; desconhecido é evidência insuficiente; divergente exige conferência.</p>
    <p>Protegido indica menos de 5 pessoas, proteção complementar ou base insuficiente. Não representa zero. Cada célula divulgável apresenta pessoas distintas / vínculos; ambas as contagens são iguais somente quando a partição é comprovadamente aditiva. Não somar escolas para obter pessoas distintas da rede.</p>
    @if (! $jornada['disponivel'])
        <p>Indisponível para a referência selecionada. Não representa zero.</p>
    @else
        @if (isset($jornada['rede']))
            <p><strong>Total da rede (pessoas distintas / vínculos):</strong>
                {{ $jornada['rede']['valor'] === null ? 'Protegido' : $valorJornada($jornada['rede']).' / '.$valorJornada($jornada['rede']) }}</p>
        @endif
        @forelse ($jornada['escolas'] as $unidade)
            <div class="integral-jornada-rolagem" tabindex="0" role="region" aria-label="Jornada comprovada - {{ $unidade['nome_escola'] }}">
                <table class="integral-jornada-tabela">
                    <caption>{{ $unidade['nome_escola'] }}</caption>
                    @if ($unidade['total']['valor'] === null)
                        <tbody><tr><td>Dados desta escola protegidos (menos de 5 pessoas ou proteção complementar)</td></tr></tbody>
                    @else
                        <thead><tr><th scope="col">Etapa</th>@foreach ($estadosJornada as $titulo)<th scope="col">{{ $titulo }}</th>@endforeach</tr></thead>
                        <tbody>
                            <tr><th scope="row">Total da escola</th><td colspan="5">{{ $valorJornada($unidade['total']) }} / {{ $valorJornada($unidade['total']) }}</td></tr>
                            @foreach ($etapasJornada as $etapa => $rotulo)
                                <tr><th scope="row">{{ $rotulo }}</th>
                                    @foreach ($estadosJornada as $estado => $titulo)
                                        @php($celula = $unidade['etapas'][$etapa][$estado])
                                        <td>{{ $celula['valor'] === null ? 'Protegido' : $valorJornada($celula).' / '.$valorJornada($celula) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endif
                </table>
            </div>
        @empty
            <p>Não há escolas disponíveis para esta consulta.</p>
        @endforelse
    @endif
</div>
