@extends('layouts.municipal')

@section('title', 'Lista de espera de vagas')
@section('body-class', 'pagina-lista-espera')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/lista-espera.css') }}?v={{ filemtime(public_path('css/lista-espera.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Lista de espera</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Educação infantil</span>
            <h1>Lista de espera de vagas</h1>
            <p>Fila por etapa e escola de preferência. A posição considera os critérios justificados de prioridade e, depois, o horário do protocolo.</p>
        </div>
        <div class="acoes-titulo">
            <x-imprimir-lista completa />
            <a class="botao secundario" href="{{ route('waitlist.publication', ['municipio' => $municipality->slug, 'ano' => request('ano')]) }}"><x-icon name="documentos" :size="16" /> Lista para publicação</a>
            <a class="botao secundario" href="{{ route('waitlist.reports', ['municipio' => $municipality->slug, 'ano' => request('ano')]) }}"><x-icon name="indicadores" :size="16" /> Relatórios</a>
            @if ($canCreate)
                <a class="botao" href="{{ route('waitlist.create', ['municipio' => $municipality->slug]) }}">Novo pedido de vaga</a>
            @endif
        </div>
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif

    @if ($preschoolWaiting > 0)
        <div class="lista-espera-alerta-pre" role="status">
            <x-icon name="alerta" :size="20" />
            <p><strong>{{ $preschoolWaiting }} {{ $preschoolWaiting === 1 ? 'criança de pré-escola aguarda' : 'crianças de pré-escola aguardam' }} vaga em {{ $year }}.</strong> A pré-escola (4 e 5 anos) é obrigatória (LDB, arts. 4º, I, e 6º): essas crianças precisam ser atendidas primeiro. <a href="{{ route('waitlist.index', ['municipio' => $municipality->slug, 'ano' => $year, 'etapa' => 'pre_1']) }}">Ver Pré I</a> ou <a href="{{ route('waitlist.index', ['municipio' => $municipality->slug, 'ano' => $year, 'etapa' => 'pre_2']) }}">Pré II</a>.</p>
        </div>
    @endif

    <section class="folha" aria-labelledby="titulo-fila-espera">
        <div class="folha-cabecalho">
            <div>
                <h2 id="titulo-fila-espera">Fila das escolas</h2>
                <p>Somente unidades de educação infantil autorizadas para a sua conta. Sem consulta pública nesta etapa.</p>
            </div>
        </div>
        <div class="folha-corpo">
            <form method="GET" class="lista-espera-filtros" action="{{ route('waitlist.index', ['municipio' => $municipality->slug]) }}">
                <div>
                    <label for="filtro-escola">Escola</label>
                    <select name="escola" id="filtro-escola">
                        <option value="">Todas as escolas autorizadas</option>
                        @foreach ($schools as $school)
                            <option value="{{ $school->id }}" @selected(($filters['escola'] ?? '') === $school->id)>{{ $school->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filtro-etapa">Etapa</label>
                    <select name="etapa" id="filtro-etapa">
                        <option value="">Todas as etapas</option>
                        @foreach ($stages as $key => $label)
                            <option value="{{ $key }}" @selected(($filters['etapa'] ?? '') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filtro-situacao">Situação</label>
                    <select name="situacao" id="filtro-situacao">
                        <option value="abertos" @selected($status === 'abertos')>Aguardando e convocados</option>
                        <option value="todos" @selected($status === 'todos')>Todas, inclusive encerradas</option>
                        @foreach ($statuses as $key => $label)
                            <option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filtro-criterio">Prioridade</label>
                    <select name="criterio" id="filtro-criterio">
                        <option value="">Qualquer prioridade</option>
                        @foreach ($criteriaFilter as $key => $criterio)
                            <option value="{{ $key }}" @selected(($filters['criterio'] ?? '') === $key)>{{ $criterio['rotulo'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filtro-espera">Tempo de espera</label>
                    <select name="espera" id="filtro-espera">
                        <option value="">Qualquer tempo</option>
                        @foreach (['30' => 'Mais de 30 dias', '60' => 'Mais de 60 dias', '90' => 'Mais de 90 dias', '180' => 'Mais de 6 meses'] as $dias => $rotulo)
                            <option value="{{ $dias }}" @selected(($filters['espera'] ?? '') === $dias)>{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="filtro-ano">Ano de ingresso</label>
                    <input type="number" id="filtro-ano" name="ano" min="2020" max="2100" value="{{ $year }}">
                </div>
                <button class="botao secundario" type="submit">Filtrar fila</button>
            </form>
            <p class="texto-ajuda lista-espera-ajuda">Posição 1 é a primeira da fila para aquela escola, etapa e ano. Mais critérios comprovados têm precedência. No empate, vale o pedido mais antigo. Convocados continuam na fila até serem atendidos ou desistirem.</p>
        </div>

        <form class="busca" role="search" method="GET" action="{{ route('waitlist.index', ['municipio' => $municipality->slug]) }}" data-pesquisa-viva="resultados-lista-espera">
            <div class="campo">
                <x-icon name="busca" :size="18" />
                <label class="sr-only" for="busca-lista-espera">Buscar por criança, responsável ou protocolo</label>
                <input type="search" id="busca-lista-espera" name="busca" maxlength="120" placeholder="Criança, responsável ou protocolo" autocomplete="off" value="{{ $search }}">
            </div>
            @foreach (['escola', 'etapa', 'situacao'] as $key)
                @if (filled($filters[$key] ?? null))<input type="hidden" name="{{ $key }}" value="{{ $filters[$key] }}">@endif
            @endforeach
            <input type="hidden" name="ano" value="{{ $year }}">
            <button class="botao" type="submit" data-botao-filtrar><x-icon name="busca" :size="16" /> Pesquisar</button>
        </form>

        <div id="resultados-lista-espera" data-lista-resultados data-resumo="{{ $items->total() }} {{ $items->total() === 1 ? 'pedido encontrado' : 'pedidos encontrados' }}.">
            <x-imprimir-lista-aviso :paginador="$items" />
        @if ($items->isEmpty())
            <div class="folha-corpo"><p>Nenhum pedido encontrado para os filtros selecionados.</p></div>
        @else
            <div class="rolagem lista-espera-rolagem">
                <table class="tabela lista-espera-tabela">
                    <thead><tr>
                        <th scope="col">Posição</th>
                        <th scope="col">Protocolo</th>
                        <th scope="col">Criança</th>
                        <th scope="col">Responsável</th>
                        <th scope="col">Escola</th>
                        <th scope="col">Etapa</th>
                        <th scope="col">Prioridades</th>
                        <th scope="col">Pedido</th>
                        <th scope="col">Espera</th>
                        <th scope="col">Situação</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr>
                                <td class="numero"><strong>{{ $item->queue_position ?? '-' }}</strong></td>
                                <td class="numero"><a href="{{ route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $item->id]) }}">{{ $item->protocol }}</a></td>
                                <td>{{ $item->child_name }}</td>
                                <td>{{ $item->guardian_name }}</td>
                                <td>{{ $item->school_name }} <small class="lista-ra">Preferência {{ $item->preference_order }}</small></td>
                                <td>{{ $stages[$item->stage] ?? $item->stage }}</td>
                                <td class="numero">{{ $item->priority_count }}</td>
                                <td class="numero">{{ \Illuminate\Support\Carbon::parse($item->requested_at)->format('d/m/Y H:i') }}</td>
                                @php
                                    $diasEspera = (int) \Illuminate\Support\Carbon::parse($item->requested_at)->startOfDay()->diffInDays(today());
                                @endphp
                                <td class="numero {{ $diasEspera > 90 && in_array($item->status, ['aguardando', 'convocado'], true) ? 'espera-longa' : '' }}">{{ $diasEspera }} {{ $diasEspera === 1 ? 'dia' : 'dias' }}</td>
                                <td>{{ $statuses[$item->status] ?? $item->status }}@if ($item->status === 'convocado' && $item->call_deadline)<br><small class="{{ $item->call_deadline < today()->toDateString() ? 'prazo-vencido' : '' }}">{{ $item->call_deadline < today()->toDateString() ? 'Prazo venceu' : 'Prazo até' }} {{ \Illuminate\Support\Carbon::parse($item->call_deadline)->format('d/m/Y') }}</small>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-lista-impressa-total :total="$items->total()" singular="pedido" plural="pedidos" :filtros="[
                'Ano de ingresso' => $year,
                'Escola' => $schools->firstWhere('id', $filters['escola'] ?? null)?->name,
                'Etapa' => isset($filters['etapa']) ? ($stages[$filters['etapa']] ?? $filters['etapa']) : null,
                'Situação' => $status === 'abertos' ? 'Aguardando e convocados' : ($status === 'todos' ? 'Todas, inclusive encerradas' : ($statuses[$status] ?? $status)),
                'Busca' => $search !== '' ? '“'.$search.'”' : null,
            ]" />
            @if ($items->hasPages())
                {{ $items->links('pagination.astuti', ['rotulo' => 'Páginas da lista de espera']) }}
            @endif
        @endif
        </div>
    </section>
    @can('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality])
        @php
            $perfilLista = \App\Models\Tenant\InstitutionProfile::current();
        @endphp
        <section class="folha so-tela" aria-labelledby="titulo-publicacao-internet">
            <div class="folha-cabecalho"><div>
                <h2 id="titulo-publicacao-internet">Publicação na internet</h2>
                <p>A LDB (art. 5º, § 1º, IV) e a Lei 14.851/2024 pedem a lista de espera publicada, por escola, na ordem de colocação. A lista pública mostra protocolo, posição, turno, data do pedido e o total de vagas de cada unidade; nunca o nome ou a data de nascimento da criança.</p>
            </div></div>
            <div class="folha-corpo">
                <form class="lista-espera-filtros" method="POST" action="{{ route('waitlist.publication.settings', ['municipio' => $municipality->slug]) }}">
                    @csrf
                    <div>
                        <label for="publicar-lista">Lista na internet</label>
                        <select id="publicar-lista" name="publicar">
                            <option value="0" @selected(! $perfilLista->waitlist_public)>Não publicar</option>
                            <option value="1" @selected($perfilLista->waitlist_public)>Publicar, sem login</option>
                        </select>
                    </div>
                    <div>
                        <label for="responsavel-lista">Nome do responsável legal</label>
                        <select id="responsavel-lista" name="responsavel">
                            <option value="1" @selected($perfilLista->waitlist_public_guardian !== false)>Mostrar (Lei 14.851/2024)</option>
                            <option value="0" @selected($perfilLista->waitlist_public_guardian === false)>Só o protocolo</option>
                        </select>
                    </div>
                    <button class="botao secundario" type="submit">Salvar publicação</button>
                </form>
                @if ($perfilLista->waitlist_public)
                    <p>Endereço para colocar no site da Prefeitura: <a href="{{ route('waitlist.public') }}">{{ route('waitlist.public') }}</a></p>
                @endif
            </div>
        </section>
    @endcan
    <div class="nota nota-uma-linha"><x-icon name="escudo" /><p><strong>Dados protegidos:</strong> a justificativa de prioridade fica restrita à gestão autorizada e não aparece na tabela da fila, nas exportações ou na auditoria.</p></div>
@endsection
