{{-- AU-042: troca de ano e matrícula no alto do boletim, abrindo no ano de referência. --}}
@if ($reportEnrollments->count() > 1)
    <form method="GET" action="{{ route('school.students.report-card.show', $studentParams) }}" class="boletim-ano-seletor">
        <label for="boletim-ano">Ano letivo</label>
        <select id="boletim-ano" name="matricula" class="entrada">
            @foreach ($reportEnrollments as $candidate)
                <option value="{{ $candidate->id }}" @selected($candidate->id === $enrollment->id)>
                    {{ $candidate->schoolYear->year }} · {{ $candidate->schoolClass->name }}@if ($reference->year?->id === $candidate->school_year_id) (ano de referência)@endif
                </option>
            @endforeach
        </select>
        <button class="botao secundario" type="submit">Abrir</button>
    </form>
@endif
