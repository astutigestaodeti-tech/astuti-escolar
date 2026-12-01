<section class="folha so-tela" aria-labelledby="titulo-versoes-boletim">
    <div class="folha-cabecalho"><div><h2 id="titulo-versoes-boletim">Prévia e versões publicadas</h2><p>Selecione o período ou consulte os lançamentos atuais. A prévia não substitui o boletim publicado.</p></div></div>
    <div class="folha-corpo politica-avaliacao-form">
        <a href="{{ route('school.students.report-card.show', [...$studentParams, 'previa' => 1]) }}">Prévia atual do ano</a>
        @foreach ($periods as $item)
            <div>
                <strong>{{ $item->number }}º {{ $item->kind }}</strong> · <a href="{{ route('school.students.report-card.show', [...$studentParams, 'periodo' => $item->id, 'previa' => 1]) }}">Prévia</a>
                @foreach ($publications->get($item->id, collect()) as $published)
                    · <a href="{{ route('school.students.report-card.show', [...$studentParams, 'periodo' => $item->id, 'versao' => $published->version]) }}">Versão {{ $published->version }}</a>
                @endforeach
            </div>
        @endforeach
    </div>
</section>
