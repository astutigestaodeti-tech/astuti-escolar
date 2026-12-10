@extends('alimentacao.execucao-base')
@section('titulo', 'Execução das refeições - rede')
@section('registro')
<section class="folha"><div class="folha-corpo">
    <h2>Totais em porções por escola</h2>
    <p>Consulta técnica interna, somente leitura, no escopo vigente da RT/QT. Somente a última revisão de cada refeição é somada. As ofertas centrais não comprovam atendimento ou demanda da escola. Nenhum dado nominal de aluno.</p>
    <p>O total é a soma das porções informadas, não uma estimativa do total faltante. O número de registros com quantidade é mostrado junto de cada soma. Zero explícito e cancelamento são distintos de não registrado.</p>
</div></section>
@if ($year)
    @forelse ($network['linhas'] as $row)
        <section class="folha"><div class="folha-corpo">
            <h2>{{ $row['escola'] }}</h2>
            <p>Escopo: {{ implode('; ', array_map(fn ($code) => $categories[$code], $row['categorias'])) }}</p>
            <h3>Alunos esperados e jornada no corte</h3>
            @foreach ($row['categorias'] as $codigo)
                <article class="cardapio-row">
                    <h4>{{ $categories[$codigo] }}</h4>
                    @include('alimentacao.execucao-alunos-jornada', ['grupo' => $alunosJornada[$row['escola_id']][$codigo] ?? [], 'categoriaAlunos' => $codigo])
                </article>
            @endforeach
            <h3>Porções e cobertura dos registros de refeições</h3>
            <p>Ofertas centrais: {{ $row['ofertas'] }} | Registradas: {{ $row['registradas'] }} | Não registradas: {{ $row['ofertas'] - $row['registradas'] }}</p>
            <p>Zero confirmado: {{ $row['zero'] }} | Canceladas: {{ $row['canceladas'] }}</p>
            <dl class="execucao-quantidades">
                @foreach (['planned_portions' => 'Previstas', 'produced_portions' => 'Produzidas', 'served_portions' => 'Servidas', 'leftover_portions' => 'Sobras'] as $field => $label)
                    <div><dt>{{ $label }}</dt><dd>{{ $row[$field]['total'] ?? 'Não informado' }} <small>({{ $row[$field]['informadas'] }} de {{ $row['ofertas'] }} ofertas com valor)</small></dd></div>
                @endforeach
            </dl>
        </div></section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhuma unidade disponível no escopo técnico vigente.</p></div></section>
    @endforelse
@else
    <section class="folha"><div class="folha-corpo"><p>Nenhum ano letivo disponível.</p></div></section>
@endif
@endsection
