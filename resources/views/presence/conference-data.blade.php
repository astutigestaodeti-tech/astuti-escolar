@php
    $nomesMeses = [1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril', 5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto', 9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'];
    $motivos = [
        'calendario_desconhecido' => 'Calendário ainda não publicado ou não confirmado',
        'cobertura_parcial' => 'Chamadas incompletas no mês',
        'pendencia' => 'Pendência no cadastro ou na apuração',
        'fora_faixa_etaria' => 'Fora da faixa etária',
    ];
@endphp

<p class="presenca-conferencia-aviso" role="note"><strong>Apoio local.</strong> A digitação no Sistema Presença federal é feita por uma pessoa. Não é lançamento nem cálculo federal homologado.</p>
@if ($dados === null)
    <p>Selecione um exercício cadastrado e uma escola autorizada para consultar.</p>
@else
    <p>{{ $dados['aviso'] }}</p>
    @if ($dados['estado_calendario'] !== 'oficial')
        <p role="status">Calendário ainda não publicado ou não confirmado para este exercício. Não há percentual disponível nem meses de apuração confirmados. A relação abaixo é do cadastro anual local, não do público federal.</p>
    @else
        <p>Percentuais diários locais, apresentados com uma casa decimal apenas para leitura. Confirme o arredondamento no sistema federal.</p>
    @endif
    <p class="presenca-conferencia-reserva">Uso restrito ao operador autorizado. Não compartilhe a lista; mantenha a impressão sob guarda institucional.</p>
    @forelse ($dados['escolas'] as $grupo)
        <section class="presenca-conferencia-escola" aria-labelledby="presenca-unidade-{{ $loop->iteration }}">
            <h3 id="presenca-unidade-{{ $loop->iteration }}">{{ $grupo['nome_escola'] }}</h3>
            @forelse (collect($grupo['linhas'])->groupBy(fn ($linha) => $linha['turma'] ?? 'Turma não comprovada')->sortKeys(SORT_NATURAL | SORT_FLAG_CASE) as $turma => $linhas)
                <div class="presenca-conferencia-turma">
                    <h4>Turma: {{ $turma }}</h4>
                    <div class="rolagem presenca-conferencia-rolagem" role="region" aria-label="Frequência de {{ $turma }}, {{ $grupo['nome_escola'] }}" tabindex="0">
                        <table class="tabela presenca-conferencia-tabela">
                            <caption>{{ $grupo['nome_escola'] }} · {{ $turma }} · {{ $ano }} · P{{ $periodo }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Aluno</th>
                                    <th scope="col">Código Inep</th>
                                    @forelse ($dados['meses'] as $mes)
                                        <th scope="col">{{ $nomesMeses[$mes] }}</th>
                                    @empty
                                        <th scope="col">Situação</th>
                                    @endforelse
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($linhas as $linha)
                                    <tr>
                                        <th scope="row">{{ $linha['nome'] }}</th>
                                        <td>{{ $linha['codigo_inep'] ?? 'Não informado' }}</td>
                                        @forelse ($dados['meses'] as $mes)
                                            @php($frequencia = collect($linha['frequencias'])->firstWhere('mes', $mes))
                                            <td>@if (($frequencia['percentual'] ?? null) !== null){{ number_format($frequencia['percentual'], 1, ',', '.') }}%@else{{ $motivos[$frequencia['motivo'] ?? $linha['motivo'] ?? 'pendencia'] ?? $motivos['pendencia'] }}@endif</td>
                                        @empty
                                            <td>{{ $motivos[$linha['motivo'] ?? 'calendario_desconhecido'] ?? $motivos['pendencia'] }}</td>
                                        @endforelse
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @empty
                <p>Nenhum aluno nesta seleção.</p>
            @endforelse
        </section>
    @empty
        <p>Nenhuma escola ativa nesta seleção.</p>
    @endforelse
@endif
