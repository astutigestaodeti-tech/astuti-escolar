@php
    use App\Attendance\SistemaPresenca;

    $rotulos = [
        SistemaPresenca::ABAIXO => 'Abaixo do mínimo',
        SistemaPresenca::SEM_CHAMADA => 'Sem chamada',
        SistemaPresenca::PENDENTE => 'Pendente de conferência',
        SistemaPresenca::EM_DIA => 'Em dia',
    ];
@endphp

@if ($ano === null)
    <div class="folha-corpo">
        <p>Não há ano letivo disponível para esta consulta.</p>
    </div>
@elseif ($linhas->isEmpty())
    <div class="folha-corpo">
        <p>Nenhum aluno encontrado nas situações selecionadas.</p>
    </div>
@else
    <div class="rolagem relatorio-presenca-rolagem">
        <table class="tabela relatorio-presenca-tabela">
            <colgroup>
                <col class="relatorio-col-escola">
                <col class="relatorio-col-turma">
                <col class="relatorio-col-aluno">
                <col class="relatorio-col-nascimento">

                @foreach ($meses as $mes)
                    <col class="relatorio-col-percentual">
                @endforeach

                <col class="relatorio-col-situacao">
                <col class="relatorio-col-lancamento">
            </colgroup>

            <thead>
                <tr>
                    <th scope="col">Escola</th>
                    <th scope="col">Turma</th>
                    <th scope="col">Aluno</th>
                    <th scope="col">Nascimento</th>

                    @foreach ($meses as $mes)
                        <th scope="col">
                            {{ ucfirst(SistemaPresenca::NOMES_DOS_MESES[$mes]) }}
                        </th>
                    @endforeach

                    <th scope="col">Situação</th>
                    <th scope="col">Lançamento no Presença</th>
                </tr>
            </thead>

            <tbody>
                @foreach ($linhas as $linha)
                    <tr>
                        <td>{{ $linha['escola'] }}</td>
                        <td>{{ $linha['turma'] }}</td>

                        <th scope="row">
                            {{ $linha['nome'] }}

                            @if ($somenteBeneficiarios)
                                <small class="relatorio-presenca-nis">
                                    NIS: {{ $linha['nis_mascarado'] ?? 'Não informado' }}
                                </small>
                            @endif
                        </th>

                        <td>{{ $linha['nascimento'] }}</td>

                        @foreach ($meses as $mes)
                            @php
                                $dados = $linha['meses'][$mes];
                            @endphp

                            <td class="relatorio-presenca-percentual">
                                @if ($dados['pendente'])
                                    A conferir
                                @elseif ($dados['percentual'] === null)
                                    Sem registro
                                @else
                                    {{ $dados['percentual'] }}%
                                @endif
                            </td>
                        @endforeach

                        <td>
                            {{ $rotulos[$linha['situacao']] }}
                        </td>

                        <td>
                            @if (! $linha['lancado'])
                                Não marcado
                            @elseif ($linha['revisar'])
                                Marcado - revisar lançamento
                            @else
                                Marcado
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif

<div class="folha-corpo relatorio-presenca-totais">
    <h2>Totais por situação</h2>

    <dl class="relatorio-presenca-resumo">
        @foreach ($totais as $situacao => $quantidade)
            <div>
                <dt>{{ $rotulos[$situacao] }}</dt>
                <dd>{{ $quantidade }}</dd>
            </div>
        @endforeach

        <div class="relatorio-presenca-total-geral">
            <dt>Total de registros</dt>
            <dd>{{ $total }}</dd>
        </div>
    </dl>

    <div class="relatorio-presenca-observacoes">
        <p>Os totais correspondem aos registros por escola e aluno. Em caso de transferência no período, o mesmo aluno pode aparecer em mais de uma escola.</p>

        <p>O lançamento marcado é um controle manual local e não constitui recibo ou confirmação do MEC.</p>

        <p>O percentual considera as marcas de frequência apuradas pelo Sistema Presença local. Ausência de registro ou matrícula a conferir não quer dizer a frequência de 0%.</p>
    </div>
</div>
