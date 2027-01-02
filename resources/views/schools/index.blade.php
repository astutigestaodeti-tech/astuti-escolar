@extends('layouts.municipal')

@section('title', 'Escolas autorizadas')

@section('trilha')
    <span>{{ $municipality->legal_name }}</span>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Escolas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Rede municipal</span>
            <h1>Escolas autorizadas</h1>
            <p>Você está vendo somente as unidades liberadas para a sua conta.</p>
        </div>
        <div class="marcadores">
            @if ($schoolYear)
                <span class="marcador">Ano letivo {{ $schoolYear->year }}</span>
            @endif
            <span class="marcador"><x-icon name="escola" :size="16" /> {{ $schools->count() }} {{ $schools->count() === 1 ? 'unidade' : 'unidades' }}</span>
            <a class="botao secundario" href="{{ route('schools.index', ['municipio' => $municipality->slug, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir lista (A4)</a>
        </div>
    </div>

    @can('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality])
        <div class="nota"><x-icon name="info" /><div><strong>Qualidade das matrículas</strong><p><a href="{{ route('enrollments.diagnostics.network', ['municipio' => $municipality->slug]) }}">Diagnóstico de matrículas da rede</a>.</p></div></div>
        <div class="nota"><x-icon name="info" /><div><strong>Gestão da rede</strong><p>Consulte os indicadores consolidados de todas as escolas. <a href="{{ route('network.panel.index', ['municipio' => $municipality->slug]) }}">Abrir painel da rede</a>. <a href="{{ route('attendance-conference.network', ['municipio' => $municipality->slug]) }}">Conferência de chamadas da rede</a>. <a href="{{ route('justifications.network', ['municipio' => $municipality->slug]) }}">Justificativas de falta</a>.</p></div></div>
    @endcan

    @can('viewWaitlist', [\App\Models\Tenant\School::class, $municipality])
        <div class="nota"><x-icon name="info" /><div><strong>Educação infantil</strong><p>Pedidos de creche e pré-escola por ordem de prioridade e protocolo. <a href="{{ route('waitlist.index', ['municipio' => $municipality->slug]) }}">Consultar lista de espera</a>.</p></div></div>
    @endcan

    @foreach ($schools as $unit)
        @if (array_key_exists($unit->id, $todayRows))
            @include('schools.today-items', ['items' => $todayRows[$unit->id], 'unit' => $unit, 'heading' => 'Hoje na escola - '.$unit->name, 'sectionId' => 'hoje-'.$unit->id])
        @endif
    @endforeach

    @if ($schools->isEmpty())
        <div class="folha vazio">
            Nenhuma escola está liberada para a sua conta. Peça à Secretaria Municipal de Educação que inclua as unidades em que você trabalha.
        </div>
    @else
        <div class="grade">
            @foreach ($schools as $school)
                <a class="folha cartao" href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">
                    <div class="cartao-topo">
                        <x-iniciais :texto="$school->name" />
                        <span class="codigo-inep">{{ $school->inep_code ? 'INEP '.$school->inep_code : 'INEP não informado' }}</span>
                    </div>
                    <h2>{{ $school->name }}</h2>
                    <div class="cartao-dados">
                        <div><strong class="numero">{{ (int) $school->classes_count }}</strong> <span>{{ (int) $school->classes_count === 1 ? 'turma' : 'turmas' }}</span></div>
                        <div><strong class="numero">{{ (int) $school->active_students_count }}</strong> <span>{{ (int) $school->active_students_count === 1 ? 'aluno ativo' : 'alunos ativos' }}</span></div>
                    </div>
                    <span class="cartao-acao">Abrir escola <x-icon name="seta" :size="16" /></span>
                </a>
            @endforeach
        </div>
    @endif

    <div class="nota"><x-icon name="escudo" /><div><strong>Acesso conferido a cada abertura.</strong><p>As permissões são verificadas em cada acesso, inclusive ao abrir um endereço diretamente.</p></div></div>
@endsection
