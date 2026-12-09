@if (($grupo['total']['valor'] ?? null) !== null)
    <p><strong>Alunos esperados:</strong> {{ $grupo['total']['valor'] }}</p>
@elseif (($grupo['total']['motivo'] ?? null) === 'protegido')
    <p>Alunos esperados: agregado protegido.</p>
@else
    <p>Fonte de alunos esperados indisponível.</p>
@endif
@if ($categoriaAlunos === 6)
    <p>Participação AEE comprovada na unidade ofertante, sem somar à matrícula curricular. Jornada curricular da origem, não duração ou presença no AEE.</p>
@else
    <p>Titularidade curricular no corte, não presença ou consumo.</p>
@endif
<dl class="execucao-quantidades">
    @foreach (['parcial' => 'Jornada parcial comprovada', 'integral' => 'Jornada integral comprovada', 'indeterminada' => 'Jornada indeterminada'] as $campo => $rotulo)
        <div><dt>{{ $rotulo }}</dt><dd>{{ $grupo[$campo]['valor'] ?? (($grupo[$campo]['motivo'] ?? null) === 'protegido' ? 'Protegido' : 'Indisponível') }}</dd></div>
    @endforeach
</dl>
@if ($categoriaAlunos !== 6)
    <p><strong>Cobertura de chamadas no corte:</strong> somente marcas admissíveis em dia letivo comprovado, não presença.</p>
    <dl class="execucao-quantidades">
        @foreach (['com_marca' => 'Com marca admissível', 'sem_marca' => 'Sem marca admissível'] as $campo => $rotulo)
            <div><dt>{{ $rotulo }}</dt><dd>{{ $grupo[$campo]['valor'] ?? (($grupo[$campo]['motivo'] ?? null) === 'protegido' ? 'Protegido' : 'Indisponível') }}</dd></div>
        @endforeach
    </dl>
@else
    <p>Cobertura de chamadas do AEE indisponível por esta fonte curricular.</p>
@endif
<p>Contagens de pessoas com proteção de grupos pequenos (limiar 5) e supressão complementar. Não inferir zero a partir de célula protegida ou indisponível.</p>
