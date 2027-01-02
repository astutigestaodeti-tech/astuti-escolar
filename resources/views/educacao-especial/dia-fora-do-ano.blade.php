{{-- AU-041: separa "sem atendimento nesta data" de "planejamento do próximo ano". --}}
@php $proximoAno = app(\App\Academics\DiaForaDoAnoLetivo::class)->proximoAno($day); @endphp
@if ($proximoAno)
    <section class="folha so-tela"><div class="folha-corpo">
        <p role="note"><strong>{{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }} não está dentro de nenhum ano letivo.</strong> O ano letivo {{ $proximoAno['ano'] }} começa em {{ $proximoAno['inicio']->format('d/m/Y') }}; o planejamento dele fica nessa data.</p>
        <a class="botao secundario" href="{{ route($rotaDia, ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $proximoAno['inicio']->toDateString()]) }}">Abrir {{ $proximoAno['inicio']->format('d/m/Y') }}, início de {{ $proximoAno['ano'] }}</a>
    </div></section>
@endif
