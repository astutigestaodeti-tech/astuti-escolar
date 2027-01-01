@php
    $publicos = array_filter($criteria, fn (array $c): bool => ! $c['sigiloso']);
    $temSigiloso = count($publicos) < count($criteria);
@endphp
<section class="lista-publicada-criterios">
    <h2>Critérios de prioridade</h2>
    <p>A ordem segue a data do pedido. Dentro de cada etapa, os pedidos com prioridade vêm antes, conforme os critérios abaixo, definidos pelo Município (Lei 14.851/2024, art. 3º, § 3º).</p>
    <ul>
        @foreach ($publicos as $criterio)
            <li><strong>{{ $criterio['rotulo'] }}:</strong> {{ $criterio['base_legal'] }}</li>
        @endforeach
    </ul>
    @if ($temSigiloso)
        <p>Alguns critérios são sigilosos por lei, como a proteção da mulher em situação de violência doméstica (Lei 11.340/2006, art. 9º, § 8º), e por isso não aparecem nesta lista. Quem quiser conferir a própria posição pode procurar a Secretaria Municipal de Educação.</p>
    @endif
</section>
