@extends('layouts.municipal')

@section('title', 'Gestão dos anos letivos')

@section('trilha')
    <a href="{{ route('network.panel.index', ['municipio' => $municipality->slug]) }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Anos letivos</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Secretaria Municipal de Educação</span>
            <h1>Gestão dos anos letivos</h1>
            <p>Planeje, abra, conclua ou reabra um ano. As operações não alteram matrículas nem documentos já emitidos.</p>
        </div>
    </div>

    @if (session('status'))
        <div class="nota sucesso" role="status">{{ session('status') }}</div>
    @endif

    <section class="folha">
        <div class="folha-cabecalho"><h2>Criar ano planejado</h2></div>
        <div class="folha-corpo">
            <p class="texto-ajuda">O ano fica planejado e não passa a aceitar lançamentos acadêmicos até ser aberto.</p>
            <form method="POST" action="{{ route('academic.school-years.store', ['municipio' => $municipality->slug]) }}" class="formulario-grade">
                @csrf
                <div class="formulario-campo">
                    <label class="rotulo" for="year">Ano</label>
                    <input class="entrada" id="year" name="year" type="number" min="1900" max="2200" required value="{{ old('year') }}">
                    @error('year')
                        <p class="campo-erro">{{ $message }}</p>
                    @enderror
                </div>
                <div class="formulario-campo">
                    <label class="rotulo" for="start_date">Início</label>
                    <input class="entrada" id="start_date" name="start_date" type="date" required value="{{ old('start_date') }}">
                    @error('start_date')
                        <p class="campo-erro">{{ $message }}</p>
                    @enderror
                </div>
                <div class="formulario-campo">
                    <label class="rotulo" for="end_date">Fim</label>
                    <input class="entrada" id="end_date" name="end_date" type="date" required value="{{ old('end_date') }}">
                    @error('end_date')
                        <p class="campo-erro">{{ $message }}</p>
                    @enderror
                </div>
                <input type="hidden" name="operation_id" value="{{ old('operation_id', (string) \Illuminate\Support\Str::uuid()) }}">
                <div class="formulario-acoes"><button class="botao primario">Criar planejamento</button></div>
            </form>
        </div>
    </section>

    <section class="folha">
        <div class="folha-cabecalho"><h2>Anos cadastrados</h2></div>
        <div class="rolagem">
            <table class="tabela">
                <thead><tr><th scope="col">Ano</th><th scope="col">Período</th><th scope="col">Situação</th><th scope="col">Ação</th></tr></thead>
                <tbody>
                    @forelse ($years as $item)
                        <tr>
                            <th scope="row"><a href="{{ route('academic.school-years.index', ['municipio' => $municipality->slug, 'ano' => $item->id]) }}">{{ $item->year }}</a></th>
                            <td>{{ $item->start_date->format('d/m/Y') }} a {{ $item->end_date->format('d/m/Y') }}</td>
                            <td>{{ ['planned' => 'Planejado', 'active' => 'Em andamento', 'completed' => 'Concluído'][$item->status] ?? $item->status }}</td>
                            <td>
                                @if ($item->status === 'planned')
                                    <form method="POST" action="{{ route('academic.school-years.open', ['municipio' => $municipality->slug, 'ano' => $item->id]) }}">
                                        @csrf
                                        <input type="hidden" name="operation_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        <button class="botao secundario">Abrir ano</button>
                                    </form>
                                @elseif ($item->status === 'completed')
                                    <span>Selecione para consultar a prévia e reabrir.</span>
                                @else
                                    <span>Selecione para consultar a prévia e concluir.</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4">Nenhum ano letivo cadastrado.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($year && $preview)
        <section class="folha">
            <div class="folha-cabecalho">
                <div><h2>Prévia de {{ $year->year }}</h2><p>Atualizada ao abrir esta página. O servidor recalcula bloqueios e avisos no envio.</p></div>
                <span class="etiqueta neutra">{{ ['planned' => 'Planejado', 'active' => 'Em andamento', 'completed' => 'Concluído'][$year->status] ?? $year->status }}</span>
            </div>
            <div class="folha-corpo">
                @error('ano')
                    <div class="nota erro" role="alert">{{ $message }}</div>
                @enderror
                <h3>Bloqueios</h3>
                @if ($preview['blockers'] === [])
                    <p>Nenhum bloqueio identificado.</p>
                @else
                    <ul>
                        @foreach ($preview['blockers'] as $blocker)
                            <li>{{ $blocker }}</li>
                        @endforeach
                    </ul>
                @endif

                <h3>Turmas e dispensas</h3>
                <div class="rolagem">
                    <table class="tabela">
                        <thead><tr><th scope="col">Escola</th><th scope="col">Turma</th><th scope="col">Alunos ativos</th><th scope="col">Fechamento</th><th scope="col">Resultado pendente</th><th scope="col">Em revisão</th><th scope="col">Transferência</th><th scope="col">Operação offline</th><th scope="col">Dispensa</th><th scope="col">Bloqueios da turma</th></tr></thead>
                        <tbody>
                            @forelse ($preview['classes'] as $row)
                                <tr>
                                    <td>{{ $row['class']->school?->name ?? 'Escola indisponível' }}</td>
                                    <th scope="row">{{ $row['class']->name }}</th>
                                    <td>{{ $row['active_enrollments'] }}</td>
                                    <td>{{ $row['is_closed'] ? 'Encerrada' : ($row['active_enrollments'] === 0 ? 'Sem alunos ativos' : 'Aberta') }}</td>
                                    <td>{{ $row['pending_results'] }}</td><td>{{ $row['review_results'] }}</td>
                                    <td>{{ $row['transfer_pending'] }}</td><td>{{ $row['offline_pending'] }}</td>
                                    <td>{{ $row['dispensation'] ?? 'Não se aplica' }}</td>
                                    <td>{{ $row['blockers'] === [] ? 'Nenhum' : implode(' ', $row['blockers']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="10">Nenhuma turma cadastrada neste ano.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <h3>Avisos</h3>
                @if ($preview['warnings'] === [])
                    <p>Não há avisos pendentes de ciência.</p>
                @else
                    <ul>
                        @foreach ($preview['warnings'] as $warning)
                            <li>{{ $warning['count'] }} {{ $warning['label'] }}.</li>
                        @endforeach
                    </ul>
                @endif

                @if ($year->status === 'active')
                    <form method="POST" action="{{ route('academic.school-years.complete', ['municipio' => $municipality->slug, 'ano' => $year->id]) }}" class="formulario-grade">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        @foreach ($preview['classes'] as $row)
                            @if ($row['dispensation'] !== null)
                                <div class="formulario-campo largo">
                                    <label class="rotulo" for="dispensa-{{ $row['class']->id }}">Motivo da dispensa: {{ $row['class']->school?->name }} / {{ $row['class']->name }} ({{ $row['dispensation'] }})</label>
                                    <textarea class="entrada" id="dispensa-{{ $row['class']->id }}" name="dispensations[{{ $row['class']->id }}]" rows="2" minlength="10" maxlength="500">{{ old('dispensations.'.$row['class']->id) }}</textarea>
                                    @error('dispensations.'.$row['class']->id)
                                        <p class="campo-erro">{{ $message }}</p>
                                    @enderror
                                </div>
                            @endif
                        @endforeach
                        @if ($preview['warnings'] !== [])
                            <div class="formulario-campo largo">
                                <label class="rotulo"><input type="checkbox" name="warnings_acknowledged" value="1" @checked(old('warnings_acknowledged'))> Li os avisos acima e estou ciente.</label>
                                @error('warnings_acknowledged')
                                    <p class="campo-erro">{{ $message }}</p>
                                @enderror
                                <label class="rotulo" for="warning_reason">Motivo para concluir mesmo com os avisos</label>
                                <textarea class="entrada" id="warning_reason" name="warning_reason" rows="2" minlength="10" maxlength="500">{{ old('warning_reason') }}</textarea>
                            </div>
                        @endif
                        <div class="formulario-campo largo">
                            <label class="rotulo" for="completion_reason">Motivo da conclusão</label>
                            <textarea class="entrada" id="completion_reason" name="reason" rows="3" minlength="10" maxlength="500" required>{{ old('reason') }}</textarea>
                            @error('reason')
                                <p class="campo-erro">{{ $message }}</p>
                            @enderror
                            <p class="texto-ajuda">Informe um motivo administrativo. Não inclua nomes ou dados de estudantes.</p>
                        </div>
                        <div class="formulario-acoes"><button class="botao primario" @disabled(! $preview['can_complete'])>Concluir ano letivo</button></div>
                    </form>
                @elseif ($year->status === 'completed')
                    <form method="POST" action="{{ route('academic.school-years.reopen', ['municipio' => $municipality->slug, 'ano' => $year->id]) }}" class="formulario-grade">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <div class="formulario-campo largo">
                            <label class="rotulo" for="reopen_reason">Motivo da reabertura</label>
                            <textarea class="entrada" id="reopen_reason" name="reason" rows="3" minlength="10" maxlength="500" required>{{ old('reason') }}</textarea>
                            @error('reason')
                                <p class="campo-erro">{{ $message }}</p>
                            @enderror
                            <p class="texto-ajuda">Não há prazo limite. Reabrir o ano não reabre turmas nem períodos.</p>
                        </div>
                        <div class="formulario-acoes"><button class="botao secundario">Reabrir ano letivo</button></div>
                    </form>
                @endif
            </div>
        </section>
    @endif
@endsection
