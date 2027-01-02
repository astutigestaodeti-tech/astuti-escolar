@php
    $grid = \App\Documents\TranscriptPrintGrid::build($printedYears);
@endphp
<div class="rolagem historico-v2-rolagem">
    <table class="historico-v2-quadro" aria-label="Quadro curricular do histórico">
        <colgroup><col class="historico-v2-componente">@foreach ($printedYears as $year)<col>@endforeach</colgroup>
        <thead>
            <tr><th scope="col">Componentes curriculares</th>
                @foreach ($printedYears as $year)
                    <th scope="col">{{ $year['year'] }}<span>{{ \App\Documents\TranscriptPrintGrid::stage($year['stage']) }}</span><small>Nota / CH{{ isset($year['component_frequency']) ? ' / FC' : '' }}</small></th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($grid['rows'] as $row)
                <tr><th scope="row">{{ $row['name'] }}</th>
                    @foreach ($printedYears as $index => $year)
                        <td><span class="historico-v2-nota">{{ \App\Documents\TranscriptPrintGrid::value($row['cells'][$index]['grade'] ?? null) }}</span><span class="historico-v2-ch">{{ \App\Documents\TranscriptPrintGrid::hours($row['cells'][$index]['hours'] ?? null) }}</span>@isset($row['cells'][$index]['component_frequency'])<span class="historico-v2-fc">{{ \App\Academics\ComponentAttendance::display($row['cells'][$index]['component_frequency']) }}</span>@endisset</td>
                    @endforeach
                </tr>
            @endforeach
            <tr class="historico-v2-total"><th scope="row">Carga horária total anual</th>
                @foreach ($printedYears as $year)<td>{{ \App\Documents\TranscriptPrintGrid::hours($year['workload_hours'] ?? null) }}</td>@endforeach
            </tr>
            <tr class="historico-v2-total"><th scope="row">Frequência{{ collect($printedYears)->contains(fn ($year) => isset($year['component_frequency'])) ? ' diária oficial' : '' }}</th>
                @foreach ($printedYears as $year)<td>{{ isset($year['frequency']) ? number_format((float) $year['frequency'], 1, ',', '.').'%' : '-' }}</td>@endforeach
            </tr>
            <tr class="historico-v2-total"><th scope="row">Resultado</th>
                @foreach ($printedYears as $year)<td>{{ ($year['result'] ?? null) === 'acompanhado' ? 'Aprovado com acompanhamento' : ucfirst($year['result'] ?? $year['situation'] ?? '-') }}</td>@endforeach
            </tr>
        </tbody>
    </table>
</div>
@if (collect($printedYears)->contains(fn ($year) => isset($year['component_frequency'])))
    <p class="historico-v2-fc-legenda">FC: frequência complementar por componente; não substitui a frequência diária oficial. @if (collect($printedYears)->contains(fn ($year) => isset($year['component_frequency']) && $year['component_frequency'] === [])) Sem componentes identificados: Não informado. @endif</p>
@endif
@if ($grid['notes'] !== [])
    <div class="historico-v2-notas">
        <h3>Notas ao quadro curricular</h3>
        @foreach ($grid['notes'] as $note)<p><strong>{{ $note['year'] }}:</strong> {{ $note['text'] }}</p>@endforeach
    </div>
@endif
<div class="historico-v2-estabelecimentos">
    <h3>Estabelecimentos de ensino por ano</h3>
    <div class="rolagem historico-v2-rolagem">
        <table class="historico-v2-escolas" aria-label="Estabelecimentos de ensino por ano">
            <thead><tr><th scope="col">Ano</th><th scope="col">Série / etapa</th><th scope="col">Escola</th><th scope="col">Município/UF</th><th scope="col">Período da matrícula</th></tr></thead>
            <tbody>
                @foreach ($printedYears as $year)
                    @foreach ($year['segments'] ?? [$year] as $segment)
                        <tr><th scope="row">{{ $year['year'] }}</th>
                            <td>{{ $segment['stage'] }}</td><td>{{ $segment['school'] }}</td>
                            <td>{{ $year['city'] }}{{ $year['state'] ? '/'.$year['state'] : '' }}</td>
                            <td>{{ \App\Documents\TranscriptPrintGrid::period($segment) }}</td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
</div>
