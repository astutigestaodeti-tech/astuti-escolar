@extends('layouts.municipal')

@section('title', $title)
@section('body-class', 'pagina-pei')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/plano-pedagogico.css') }}?v={{ filemtime(public_path('css/plano-pedagogico.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('school.students.show', \Illuminate\Support\Arr::only($params, ['municipio', 'escola', 'aluno'])) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">{{ $title }}</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Planejamento pedagógico - PAEE</span><h1>{{ $title }}</h1><p>{{ $student->full_name }} | {{ $school->name }} | Ano letivo {{ $year }}</p></div>
        <div class="acoes-linha">
            <a class="botao secundario" href="{{ route('school.students.plans.show', [...$params, 'tipo' => $params['tipo'] === 'pei' ? 'estudo-de-caso' : 'pei']) }}">{{ $params['tipo'] === 'pei' ? 'Estudo de caso pedagógico' : 'Plano educacional individualizado (PEI)' }}</a>
        </div>
    </div>
    @include('educacao-especial.plano-aviso')
    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->has('plano_pedagogico'))
        <div class="status-erro" role="alert">{{ $errors->first('plano_pedagogico') }}</div>
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Versão vigente</h2><p>Um rascunho ou uma publicação futura não interrompe a vigência anterior antes da data de início.</p></div></div>
        <div class="folha-corpo pei-corpo">
            @if ($vigente === null)
                <p role="status">Ainda não há plano vigente para este estudante.</p>
            @else
                @include('educacao-especial.plano-dados', ['versao' => $vigente])
                @if ($vigente['review_due_on'] < $today)
                    <p role="status">Revisão prevista vencida. A versão continua vigente até substituição ou encerramento.</p>
                @endif
                <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.plans.print', $params) }}">Imprimir versão vigente em A4</a></div>
            @endif
        </div>
    </section>
    @if ($agendada !== null)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Vigência agendada</h2></div></div>
            <div class="folha-corpo pei-corpo">
                <p role="status">Vigência a partir de {{ \Illuminate\Support\Carbon::parse($agendada['valid_from'])->format('d/m/Y') }}. Ainda não está vigente.</p>
                @include('educacao-especial.plano-dados', ['versao' => $agendada])
                @if ($vigente === null)
                    <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.plans.print', $params) }}">Imprimir versão agendada em A4</a></div>
                @endif
            </div>
        </section>
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Última versão registrada</h2><p>Cada gravação cria uma versão imutável.</p></div></div>
        <div class="folha-corpo pei-corpo">
            @if ($cabeca === null)
                <p>Nenhum planejamento registrado.</p>
            @else
                <p><strong>Versão {{ $cabeca['revision'] }}:</strong> {{ ['draft' => 'Rascunho', 'active' => ($cabeca['valid_from'] > $today ? 'Publicada com vigência agendada' : 'Tornada vigente'), 'closed' => 'Encerrada'][$cabeca['status']] }}</p>
                @if ($cabeca['id'] !== ($vigente['id'] ?? null) && $cabeca['id'] !== ($agendada['id'] ?? null))
                    @include('educacao-especial.plano-dados', ['versao' => $cabeca])
                @endif
            @endif
        </div>
    </section>
    @if ($canDraft)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>{{ $cabeca === null ? 'Criar rascunho' : 'Registrar nova revisão' }}</h2><p>Salvar não torna a versão vigente.</p></div></div>
            <div class="folha-corpo pei-corpo">
                <form method="POST" action="{{ route('school.students.plans.draft', $params) }}" class="pei-form" autocomplete="off">
                    @csrf
                    @if ($cabeca !== null)<input type="hidden" name="anterior" value="{{ $cabeca['id'] }}">@endif
                    <div class="pei-grade">
                        <label>Início previsto <input class="entrada" name="inicio" type="date" min="{{ $startDate }}" value="{{ max($startDate, $cabeca['valid_from'] ?? $startDate) }}" required></label>
                        <label>Periodicidade de revisão (dias) <input class="entrada" name="periodicidade" type="number" min="1" max="365" step="1" value="{{ $cabeca['review_interval_days'] ?? 30 }}" required></label>
                    </div>
                    <p class="pei-nota">A data de revisão prevista será calculada a partir do início. Para tornar vigente, escolha hoje ou data futura dentro da matrícula e do ano letivo. A publicação futura passa a valer somente na data prevista.</p>
                    @foreach ($texts as $field => $label)
                        <label>{{ $label }} <input class="entrada" name="{{ $field }}" type="text" minlength="3" maxlength="500" value="{{ $cabeca[$field] ?? '' }}" required></label>
                    @endforeach
                    <fieldset class="pei-participantes">
                        <legend>Participação registrada por função</legend>
                        <div class="pei-grade">
                            @foreach ($participants as $field => $label)
                                <label>{{ $label }}
                                    <select class="entrada" name="{{ $field }}" required>
                                        <option value="0" @selected(! ($cabeca[$field] ?? false))>Não registrada</option>
                                        <option value="1" @selected($cabeca[$field] ?? false)>Registrada</option>
                                    </select>
                                </label>
                            @endforeach
                        </div>
                        <p class="pei-nota">Confirme a participação efetiva da coordenação e de pelo menos um professor para tornar vigente. Ciência da família não é condição para publicação.</p>
                    </fieldset>
                    <div class="acoes-linha"><button class="botao primario" type="submit">Salvar rascunho</button></div>
                </form>
            </div>
        </section>
    @else
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Nova versão indisponível</h2></div></div>
            <div class="folha-corpo"><p>Não é possível criar ou tornar vigente um planejamento nesta matrícula ou neste ano letivo. A ausência de plano não impede atendimento.</p></div>
        </section>
    @endif
    @if ($canDraft && ($cabeca['status'] ?? null) === 'draft')
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Tornar vigente</h2><p>Uma nova versão substitui o plano vigente na data de início, sem apagar os anteriores.</p></div></div>
            <div class="folha-corpo pei-corpo">
                <form method="POST" action="{{ route('school.students.plans.activate', $params) }}" class="pei-form">
                    @csrf
                    <input type="hidden" name="anterior" value="{{ $cabeca['id'] }}">
                    <label class="pei-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo o conteúdo pedagógico e a ativação da versão atual.</label>
                    <div class="acoes-linha"><button class="botao primario" type="submit">Tornar vigente</button></div>
                </form>
            </div>
        </section>
    @endif
    @if ($cabeca !== null && $cabeca['status'] !== 'closed')
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Encerrar planejamento</h2><p>Encerra a cadeia e eventual versão vigente; não encerra a matrícula nem o atendimento.</p></div></div>
            <div class="folha-corpo pei-corpo">
                <form method="POST" action="{{ route('school.students.plans.close', $params) }}" class="pei-form">
                    @csrf
                    <input type="hidden" name="anterior" value="{{ $cabeca['id'] }}">
                    <label>Data de encerramento (fim exclusivo) <input class="entrada" type="date" name="fim" value="{{ $closeDate }}" max="{{ $today }}" required></label>
                    <label class="pei-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo o encerramento do planejamento, não do atendimento.</label>
                    <div class="acoes-linha"><button class="botao secundario" type="submit">Encerrar planejamento</button></div>
                </form>
            </div>
        </section>
    @endif
@endsection
