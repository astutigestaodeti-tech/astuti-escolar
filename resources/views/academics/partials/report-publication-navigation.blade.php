<section class="folha so-tela" aria-labelledby="titulo-versoes-boletim">
    <div class="folha-corpo politica-avaliacao-form">
        <p><strong>{{ $reference->label() }}:</strong> {{ $reference->year?->year ?? 'não definido' }}.</p>
        <form method="GET" action="{{ route('school.students.report-card.show', $studentParams) }}" class="notas-filtros">
            <label for="matricula-boletim">Vínculo e ano letivo
                <select id="matricula-boletim" name="matricula">
                    @foreach ($reportEnrollments as $candidate)
                        <option value="{{ $candidate->id }}" @selected($candidate->id === $enrollment->id)>
                            {{ $candidate->schoolYear->year }} · {{ $candidate->schoolClass->name }}
                        </option>
                    @endforeach
                </select>
            </label>
            <div class="formulario-acoes"><button class="botao secundario" type="submit">Consultar matrícula</button></div>
        </form>
    </div>
    <div class="folha-cabecalho"><div><h2 id="titulo-versoes-boletim">Prévia e versões publicadas</h2><p>Selecione o período ou consulte os lançamentos atuais. A prévia não substitui o boletim publicado.</p></div></div>
    <div class="folha-corpo politica-avaliacao-form">
        <a href="{{ route('school.students.report-card.show', [...$studentParams, 'matricula' => $enrollment->id, 'previa' => 1]) }}">Prévia atual do ano</a>
        @foreach ($periods as $item)
            <div>
                <strong>{{ $item->number }}º {{ $item->kind }}</strong> · <a href="{{ route('school.students.report-card.show', [...$studentParams, 'matricula' => $enrollment->id, 'periodo' => $item->id, 'previa' => 1]) }}">Prévia</a>
                @foreach ($publications->get($item->id, collect()) as $published)
                    · <a href="{{ route('school.students.report-card.show', [...$studentParams, 'matricula' => $enrollment->id, 'periodo' => $item->id, 'versao' => $published->version]) }}">Versão {{ $published->version }}</a>
                @endforeach
            </div>
        @endforeach
    </div>
</section>
