<article class="integral-jornada-operacional" aria-labelledby="integral-operacional-titulo">
    <h3 id="integral-operacional-titulo">Lista operacional de turmas para correção</h3>
    <p>Somente divergências ou pendências do cadastro de jornada das turmas, sem alunos, matrículas ou contagens individuais.</p>
    @if (! $jornada['operacional_disponivel'])
        <p>Consulte a data de hoje dentro do ano letivo para conferir os cadastros atuais. Não há histórico de jornada comprovado.</p>
    @elseif ($jornada['operacional'] === [])
        <p>Nenhuma pendência de jornada identificada nos cadastros consultados.</p>
    @else
        <div class="integral-jornada-rolagem" tabindex="0" role="region" aria-label="Lista operacional de turmas">
            <table class="integral-jornada-tabela integral-jornada-correcoes">
                <thead><tr><th scope="col">Escola</th><th scope="col">Turma</th><th scope="col">O que conferir ou corrigir</th></tr></thead>
                <tbody>
                    @foreach ($jornada['operacional'] as $linha)
                        <tr><td>{{ $linha['escola'] }}</td><th scope="row">{{ $linha['turma'] }}</th><td>
                            <ul>@foreach ($linha['orientacoes'] as $orientacao)<li>{{ $orientacao }}</li>@endforeach</ul>
                        </td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</article>
