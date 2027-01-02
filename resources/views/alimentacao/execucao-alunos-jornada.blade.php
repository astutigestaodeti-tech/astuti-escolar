@if (($grupo['total']['valor'] ?? null) !== null)
    <p><strong>Alunos esperados:</strong> {{ $grupo['total']['valor'] }}</p>
@elseif (($grupo['total']['motivo'] ?? null) === 'protegido')
    <p>Alunos esperados: agregado protegido.</p>
@else
    <p>Ainda não há matrículas para contar os alunos esperados.</p>
@endif
@if ($categoriaAlunos === 6)
    <p>Alunos do AEE na escola que oferece o atendimento, sem somar à matrícula da turma comum. A jornada é a da turma comum.</p>
@else
    <p>Alunos matriculados na data. Não mostra quem comeu.</p>
@endif
<dl class="execucao-quantidades">
    @foreach (['parcial' => 'Jornada parcial comprovada', 'integral' => 'Jornada integral comprovada', 'indeterminada' => 'Jornada indeterminada'] as $campo => $rotulo)
        <div><dt>{{ $rotulo }}</dt><dd>{{ $grupo[$campo]['valor'] ?? (($grupo[$campo]['motivo'] ?? null) === 'protegido' ? 'Protegido' : 'Indisponível') }}</dd></div>
    @endforeach
</dl>
@if ($categoriaAlunos !== 6)
    <p><strong>Chamadas feitas até a data:</strong> só conta dia letivo com chamada lançada.</p>
    <dl class="execucao-quantidades">
        @foreach (['com_marca' => 'Com marca admissível', 'sem_marca' => 'Sem marca admissível'] as $campo => $rotulo)
            <div><dt>{{ $rotulo }}</dt><dd>{{ $grupo[$campo]['valor'] ?? (($grupo[$campo]['motivo'] ?? null) === 'protegido' ? 'Protegido' : 'Indisponível') }}</dd></div>
        @endforeach
    </dl>
@else
    <p>Cobertura de chamadas do AEE indisponível por esta fonte curricular.</p>
@endif
<p>Contagens de pessoas com proteção de grupos pequenos (limiar 5) e supressão complementar. Não inferir zero a partir de célula protegida ou indisponível.</p>
