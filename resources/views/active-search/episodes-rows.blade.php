<p>{{ \App\Support\Plural::de($total, 'episódio em andamento', 'episódios em andamento') }}, em ordem alfabética.@if ($lastPage > 1) Página {{ $currentPage }} de {{ $lastPage }}.@endif</p>
@forelse ($rows as $row)
    <article class="apoio-funcao">
        <h3>{{ $row['student'] }}</h3>
        <p>Situação: {{ $row['state'] }}. Responsável: {{ $row['responsible'] }}.</p>
        <p>Próxima ação: {{ $row['action'] }}.</p>
        <p>Prazo interno: {{ \Illuminate\Support\Carbon::parse($row['due'])->format('d/m/Y') }}.
            @if ($row['overdue']) <strong class="episodio-prazo-vencido">Prazo vencido</strong>@endif
        </p>
        @if ($row['transferred'])<p class="apoio-pendencia">Transferência registrada - sem resolução automática.</p>@endif
        <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.episodes.show', $row['params']) }}">Consultar histórico da matrícula</a></div>
    </article>
@empty
    <p>Nenhum episódio em andamento nesta página e ano letivo.</p>
@endforelse
