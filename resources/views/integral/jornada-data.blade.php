@php
    $etapasJornada = \App\Equity\ProtecaoDeDivulgacao::ETAPAS_TEMPO_INTEGRAL;
    $estadosJornada = \App\Equity\ProtecaoDeDivulgacao::ESTADOS_TEMPO_INTEGRAL;
    $valorJornada = static fn (array $celula): string => $celula['valor'] === null ? 'Protegido' : number_format($celula['valor'], 0, ',', '.');
@endphp
<div class="integral-jornada-dados">
    <p>Conta os alunos pela jornada cadastrada na turma. "Integral comprovado" é turma com pelo menos 7 horas (420 minutos) em cada dia letivo. Não mede a frequência de cada aluno nem comprova vagas. "Deduzido" é só uma indicação, "Sem informação" quer dizer que falta o cadastro e "Diferente" pede conferência.</p>
    <p class="legenda-indicadores"><strong>Como ler:</strong> "Protegido" esconde números de grupos com menos de 5 alunos, para não identificar ninguém, e não é zero. Não some as escolas para achar o total da rede: um aluno pode estar em mais de uma.</p>
    @if (! $jornada['disponivel'])
        <p class="aviso-vazio">Não há dados para esta data. Escolha uma data dentro do ano letivo, até hoje.</p>
    @else
        @if (isset($jornada['rede']))
            <p><strong>Total de alunos da rede:</strong>
                {{ $valorJornada($jornada['rede']) }}</p>
        @endif
        @forelse ($jornada['escolas'] as $unidade)
            <div class="integral-jornada-rolagem" tabindex="0" role="region" aria-label="Jornada comprovada - {{ $unidade['nome_escola'] }}">
                <table class="integral-jornada-tabela">
                    <caption>{{ $unidade['nome_escola'] }}</caption>
                    @if ($unidade['total']['valor'] === null)
                        <tbody><tr><td>Números desta escola ocultos: menos de 5 alunos no grupo.</td></tr></tbody>
                    @else
                        <thead><tr><th scope="col">Etapa</th>@foreach ($estadosJornada as $titulo)<th scope="col">{{ $titulo }}</th>@endforeach</tr></thead>
                        <tbody>
                            <tr><th scope="row">Total da escola</th><td colspan="5">{{ $valorJornada($unidade['total']) }}</td></tr>
                            @foreach ($etapasJornada as $etapa => $rotulo)
                                <tr><th scope="row">{{ $rotulo }}</th>
                                    @foreach ($estadosJornada as $estado => $titulo)
                                        @php($celula = $unidade['etapas'][$etapa][$estado])
                                        <td class="numero">{{ $valorJornada($celula) }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    @endif
                </table>
            </div>
        @empty
            <p class="aviso-vazio">Nenhuma escola ativa para mostrar. Confira o cadastro em Escolas.</p>
        @endforelse
    @endif
</div>
