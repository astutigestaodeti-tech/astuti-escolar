@extends('layouts.municipal')
@section('title', 'Busca ativa da rede')
@section('body-class', 'pagina-busca-ativa')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/busca-ativa.css') }}?v={{ filemtime(public_path('css/busca-ativa.css')) }}">
@endpush
@php($params = ['municipio' => $municipality->slug])
@section('content')
    <div class="folha-titulo"><div><span class="contexto">Secretaria Municipal de Educação</span><h1>Busca ativa da rede</h1><p>Acompanhamento de casos de risco de abandono e retornos à escola.</p></div></div>
    @if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if(session('aviso_busca_ativa'))
        <div class="aviso-demo" role="status">A busca ativa com o nome de cada aluno de {{ session('aviso_busca_ativa') }} fica com a direção e a secretaria da escola. Aqui a gestão municipal vê os números da escola, sem nomes, destacados na tabela abaixo.</div>
    @endif
    @if($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Ano letivo</h2><p>Selecione o período de acompanhamento.</p></div></div>
        <div class="folha-corpo">
            @can('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality])
                <p><a class="botao secundario" href="{{ route('active-search.indicators', [...$params, 'ano' => $year?->id]) }}">Indicadores da busca ativa</a></p>
            @endcan
            <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
            <form method="GET" action="{{ route('active-search.network', $params) }}" class="busca-ativa-form">
                <label>Ano <select name="ano" class="entrada" required>
                    @if ($year === null)
                        <option value="" selected>Selecione o ano</option>
                    @endif
                    @foreach ($years as $option)
                        <option value="{{ $option->year }}" @selected($option->id === $year?->id)>{{ $option->year }}</option>
                    @endforeach
                </select></label>
                <button type="submit" class="botao">Consultar</button>
            </form>
        </div>
    </section>
    @if($year)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Parâmetros dos alertas por modalidade</h2><p>Versões por ano letivo; a norma municipal pode antecipar o gatilho legal, nunca ultrapassar 30% da tolerância anual.</p></div></div>
            <div class="folha-corpo">
                @foreach(\App\Attendance\AttendanceAlertPolicy::MODALITIES as $modality => $label)
                    @php($policy = $versions->get($modality))
                    <h3>{{ $label }} - {{ $policy['version'] ? 'Versão '.$policy['version'] : 'Parâmetros anteriores / padrão' }}</h3>
                    <form method="POST" action="{{ route('active-search.parameters', $params) }}" class="busca-ativa-form">
                        @csrf
                        <input type="hidden" name="ano_id" value="{{ $year->id }}">
                        <input type="hidden" name="modalidade" value="{{ $modality }}">
                        <label>Dias letivos consecutivos <input class="entrada" type="number" name="dias" min="1" max="30" value="{{ $policy['days'] }}" required></label>
                        <label>Frequência mensal mínima (%) <input class="entrada" type="number" name="frequencia" min="1" max="100" value="{{ $policy['percentage'] }}" required></label>
                        <label>Gatilho (% da tolerância) <input class="entrada" type="number" name="percentual_legal" min="1" max="30" value="{{ $policy['legal_percentage'] }}" required></label>
                        @if($modality === 'eja')
                            <label>Mínimo anual EJA (%) <input class="entrada" type="number" name="minimo_eja" min="1" max="100" value="{{ $policy['eja_minimum'] }}" required></label>
                        @endif
                        <button type="submit" class="botao">Salvar parâmetros</button>
                    </form>
                @endforeach
                <p class="texto-ajuda">Alerta pedagógico: sequência de F ou frequência mensal abaixo do limite. Risco anual: frequência registrada e projeção com dias letivos restantes. Gatilho legal: F + J acima do limite, independentemente de caso de busca ativa. Nenhuma comunicação automática.</p>
            </div>
        </section>
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Casos por escola</h2><p>Retornos no mês corrente e média de dias corridos desde a abertura até o primeiro retorno informado.</p></div></div>
            <div class="rolagem busca-ativa-rolagem"><table class="tabela busca-ativa-tabela">
                <thead><tr><th scope="col">Escola</th><th scope="col">Alerta pedagógico</th><th scope="col">Risco de não atingir o mínimo anual</th><th scope="col">Gatilho legal</th><th scope="col">Ofícios enviados</th><th scope="col">Recibos</th><th scope="col">Casos em acompanhamento</th><th scope="col">Retornos no mês</th><th scope="col">Tempo médio até o retorno</th></tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr @if(request()->query('escola') === $row['school']->id) class="linha-destaque" aria-current="true" @endif><th scope="row">{{ $row['school']->name }}</th><td>{{ $row['pedagogical'] }}</td><td>{{ $row['annual_risk'] }}</td><td>{{ $row['legal'] }}</td><td>{{ $row['sent'] }}</td><td>{{ $row['received'] }}</td><td>{{ $row['open'] }}</td><td>{{ $row['returns'] }}</td><td>{{ $row['average'] === null ? 'Sem retorno' : number_format($row['average'], 1, ',', '.').' dias' }}</td></tr>
                @endforeach
                <tr><th scope="row">Total</th><td>{{ $rows->sum('pedagogical') }}</td><td>{{ $rows->sum('annual_risk') }}</td><td>{{ $rows->sum('legal') }}</td><td>{{ $rows->sum('sent') }}</td><td>{{ $rows->sum('received') }}</td><td>{{ $rows->sum('open') }}</td><td>{{ $rows->sum('returns') }}</td><td>{{ $networkAverage === null ? 'Sem retorno' : number_format($networkAverage, 1, ',', '.').' dias' }}</td></tr>
                </tbody>
            </table></div>
            <div class="folha-corpo"><p class="texto-ajuda">Casos em acompanhamento incluem os abertos e encaminhados. O painel não exibe nomes ou motivos familiares.</p></div>
        </section>
    @else
        <section class="folha"><div class="folha-corpo"><p>Cadastre um ano letivo antes de configurar a busca ativa.</p></div></section>
    @endif
@endsection
