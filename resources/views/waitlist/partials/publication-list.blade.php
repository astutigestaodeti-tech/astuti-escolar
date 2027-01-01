{{--
    Fila publicada: por escola e etapa, na ordem de colocação, com o total de vagas da unidade
    e o turno desejado (Lei 2.937/2019 de Santa Isabel, art. 3º). Nunca mostra nome nem
    nascimento da criança; o nome do responsável legal depende da escolha do município.
--}}
@forelse ($groups as $chave => $linhas)
    @php
        [$escolaId, $etapa] = explode('|', $chave, 2);
        $vagas = $vacancies[$escolaId] ?? null;
    @endphp
    <section class="lista-publicada-grupo">
        <h2>{{ $linhas->first()->school_name }} - {{ $stages[$etapa] ?? $etapa }}</h2>
        <p class="lista-publicada-vagas">Vagas totais da unidade em {{ $year }}: <strong>{{ $vagas === null ? 'não informado' : number_format($vagas, 0, ',', '.') }}</strong>. Em espera nesta etapa: <strong>{{ $linhas->count() }}</strong>.</p>
        <table class="tabela-documento">
            <thead><tr>
                <th scope="col" class="numero">Posição</th>
                <th scope="col">Protocolo</th>
                @if ($showGuardian)<th scope="col">Responsável legal</th>@endif
                <th scope="col">Turno</th>
                <th scope="col">Data do pedido</th>
            </tr></thead>
            <tbody>
                @foreach ($linhas as $linha)
                    <tr>
                        <td class="numero">{{ $linha->queue_position ?? '-' }}º</td>
                        <td>{{ $linha->protocol }}</td>
                        @if ($showGuardian)<td>{{ $linha->guardian_name }}</td>@endif
                        <td>{{ $shifts[$linha->desired_shift] ?? '-' }}</td>
                        <td>{{ \Illuminate\Support\Carbon::parse($linha->requested_at)->timezone('America/Sao_Paulo')->format('d/m/Y') }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@empty
    <p class="vazio">Não há pedidos em espera com estes filtros.</p>
@endforelse
