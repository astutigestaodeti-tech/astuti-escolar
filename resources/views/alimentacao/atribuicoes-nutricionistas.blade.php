@extends('layouts.municipal')
@section('title', 'Gestão de nutricionistas')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug];
    $base = route('meals.nutritionists.index', $params);
@endphp
@section('trilha')
<a href="{{ route('meals.menu', $params) }}">Alimentação escolar</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Gestão de nutricionistas</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Gestão municipal</span>
<h1>Gestão de nutricionistas</h1><p>Designação administrativa da responsável técnica e do quadro técnico do PNAE.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Atribuições profissionais</h2><p>A vigência da designação não certifica, por si só, autoridade técnica.</p></div></div>
    <div class="folha-corpo">
        <form method="GET" action="{{ $base }}" class="alimentacao-form">
            <label>Vigência <select class="entrada" name="estado">
                <option value="">Todas</option>
                @foreach(['vigente' => 'Atual', 'futura' => 'Futura', 'encerrada' => 'Encerrada'] as $value => $label)
                    <option value="{{ $value }}" @selected(($filter['estado'] ?? '') === $value)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Tipo <select class="entrada" name="tipo">
                <option value="">Todos</option>
                @foreach($types as $value => $label)
                    <option value="{{ $value }}" @selected((string) ($filter['tipo'] ?? '') === (string) $value)>{{ $label }}</option>
                @endforeach
            </select></label>
            <button class="botao" type="submit">Consultar</button>
            <a class="botao secundario" href="{{ $base }}">Limpar filtros</a>
        </form>
    </div>
    @if($assignments->isEmpty())
        <div class="folha-corpo"><p>Nenhuma atribuição encontrada.</p></div>
    @else
        <div class="rolagem alimentacao-rolagem">
            <table class="tabela alimentacao-tabela">
                <thead><tr><th scope="col">Tipo</th><th scope="col">Região do CRN</th><th scope="col">Vigência</th><th scope="col">Escolas</th><th scope="col">Ações</th></tr></thead>
                <tbody>
                @foreach($assignments as $assignment)
                    <tr>
                        <th scope="row">{{ $types[(int) $assignment->assignment_type] }}</th>
                        <td>{{ $assignment->crn_region }}ª região</td>
                        <td>
                            {{ \Illuminate\Support\Carbon::parse($assignment->valid_from)->format('d/m/Y') }} a
                            {{ $assignment->valid_until ? \Illuminate\Support\Carbon::parse($assignment->valid_until)->format('d/m/Y') : 'sem fim definido' }}
                            <small>
                                @if($assignment->valid_until !== null && ($assignment->valid_until <= $today || $assignment->valid_until <= $assignment->valid_from))
                                    Encerrada
                                @elseif($assignment->valid_from > $today)
                                    Futura
                                @else
                                    Vigência atual
                                @endif
                            </small>
                        </td>
                        <td>{{ $scopes->has($assignment->id) ? $scopes->get($assignment->id)->pluck('name')->implode(', ') : 'Rede municipal' }}</td>
                        <td>
                            @if($assignment->valid_until === null)
                                <a class="botao secundario" href="{{ route('meals.nutritionists.close-form', [...$params, 'atribuicao' => $assignment->id]) }}">Encerrar</a>
                            @else
                                Fim registrado
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="folha-corpo">{{ $assignments->links('pagination.astuti', ['rotulo' => 'Páginas das atribuições']) }}</div>
    @endif
</section>
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Nova designação</h2><p>Confira os documentos antes de enviar. Eles não serão reapresentados após a gravação ou o desafio de segurança.</p></div></div>
    <div class="folha-corpo">
        @if($professionals->isEmpty())
            <p>Não há profissionais ativos vinculados ao PNAE nesta rede.</p>
        @else
            <form method="POST" action="{{ route('meals.nutritionists.store', $params) }}" class="alimentacao-form" autocomplete="off">
                @csrf
                <label>Profissional
                    <select class="entrada" name="profissional" required>
                        <option value="">Selecione</option>
                        @foreach($professionals as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                    </select>
                </label>
                <label>Tipo de atribuição
                    <select class="entrada" name="tipo" required>
                        <option value="">Selecione</option>
                        @foreach($types as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                    </select>
                </label>
                <label>Região do CRN
                    <select class="entrada" name="regiao" required>
                        <option value="">Selecione</option>
                        @for($region = 1; $region <= 20; $region++)<option value="{{ $region }}">{{ $region }}ª região</option>@endfor
                    </select>
                </label>
                <label>Número do CRN <input class="entrada" name="crn" maxlength="24" required autocomplete="off"></label>
                <label>Número da ART ou DQT <input class="entrada" name="documento" maxlength="40" required autocomplete="off"></label>
                <label>Validade do documento <input class="entrada" name="validade" type="date" required></label>
                <label>Referência do ato de designação <input class="entrada" name="referencia" minlength="3" maxlength="120" required autocomplete="off"></label>
                <label>Vínculo direto como pessoa física
                    <select class="entrada" name="vinculo_direto" required>
                        <option value="">Selecione</option><option value="1">Sim</option><option value="0">Não</option>
                    </select>
                    <small>Obrigatório para RT.</small>
                </label>
                <label>Início da vigência <input class="entrada" name="inicio" type="date" value="{{ $today }}" required></label>
                <label class="alimentacao-largo">Escolas abrangidas (somente QT)
                    <select class="entrada" name="escolas[]" multiple size="4">
                        @foreach($schools as $school)<option value="{{ $school->id }}">{{ $school->name }}</option>@endforeach
                    </select>
                    <small>Sem escolas selecionadas, a abrangência é a rede. A RT sempre atua na rede.</small>
                </label>
                <button class="botao" type="submit">Registrar designação</button>
            </form>
        @endif
    </div>
</section>
@endsection
