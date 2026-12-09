@extends('layouts.municipal')
@section('title', 'Sondagem de alfabetização')
@section('body-class', 'pagina-alfabetizacao pagina-sondagem-versionada')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/alfabetizacao.css') }}?v={{ filemtime(public_path('css/alfabetizacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
    $currentLevels = $levels->get($rubric->id);
    $legacyWriting = \App\Models\Tenant\LiteracyAssessment::WRITING;
    $legacyReading = \App\Models\Tenant\LiteracyAssessment::READING;
@endphp
@section('content')
    <div class="folha-titulo"><div><span class="contexto">{{ $school->name }} | {{ $class->schoolYear->year }}</span><h1>Sondagem de alfabetização</h1><p>{{ $class->name }}. Rubrica pedagógica interna provisória da rede municipal. Não equivale ao ICA nem ao Saeb.</p></div></div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Bimestre da sondagem</h2></div></div>
        <div class="folha-corpo">
            <form class="alfabetizacao-form" method="GET" action="{{ route('school.literacy.classroom', $params) }}">
                <label>Bimestre <select class="entrada" name="bimestre">@foreach(range(1,4) as $n)<option value="{{ $n }}" @selected($term === $n)>{{ $n }}º bimestre</option>@endforeach</select></label>
                <button class="botao" type="submit">Consultar</button>
            </form>
            <p>Rubrica vigente para novos registros: versão {{ $rubric->version }}.</p>
            @if ($closed)<p>Ano letivo encerrado ou indisponível. Somente consulta.</p>
            @elseif ($periodClosed)<p>Bimestre fechado. Somente revisão pela direção ou coordenação autorizada.</p>
            @elseif (!$canRegister)<p>Bimestre indisponível para lançamento.</p>
            @endif
            <p class="texto-ajuda">Sem nota numérica, equivalência automática ou alteração do resultado final.</p>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Nova observação da turma</h2><p>Informe a data efetiva da observação e os níveis da versão {{ $rubric->version }}.</p></div></div>
        <div class="folha-corpo">
            @if ($entries->isEmpty())
                <p>Nenhuma matrícula ativa com etapa curricular comprovada nesta turma.</p>
            @elseif ($canRegister)
                <form method="POST" action="{{ route('school.literacy.versioned.store', $params) }}" autocomplete="off">
                    @csrf
                    <input type="hidden" name="bimestre" value="{{ $term }}">
                    <input type="hidden" name="rubrica" value="{{ $rubric->id }}">
                    <div class="alfabetizacao-form">
                        <label>Data da observação <input class="entrada" type="date" name="observado_em" min="{{ $min }}" max="{{ $max }}" required></label>
                    </div>
                    <div class="alfabetizacao-rolagem">
                        <table class="tabela alfabetizacao-tabela alfabetizacao-lancamento">
                            <thead><tr><th scope="col">Aluno</th><th scope="col">Escrita</th><th scope="col">Leitura</th></tr></thead>
                            <tbody>
                                @foreach($entries as $entry)
                                    <tr><th scope="row">{{ $entry->full_name }}</th>
                                        @foreach([1 => 'escrita', 2 => 'leitura'] as $domain => $field)
                                            <td><select class="entrada" name="sondagem[{{ $entry->id }}][{{ $field }}]" aria-label="{{ ucfirst($field) }} de {{ $entry->full_name }}"><option value="">Não lançar</option>
                                                @foreach($currentLevels->get($domain, collect()) as $level)
                                                    <option value="{{ $level->level_code }}">{{ $level->label }}</option>
                                                @endforeach
                                            </select></td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="alfabetizacao-form"><button class="botao" type="submit">Salvar observações da turma</button></div>
                    <p class="texto-ajuda">Deixe os dois campos em branco para não lançar. O nível Não observado (0) é um registro explícito, distinto de ausência de registro. Para corrigir uma observação existente, utilize a revisão individual.</p>
                </form>
            @else
                <p>Não é possível registrar novas observações neste bimestre.</p>
            @endif
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Critérios da rubrica vigente</h2><p>Versão {{ $rubric->version }}. Os códigos identificam níveis; não são notas.</p></div></div>
        <div class="folha-corpo">
            @foreach([1 => 'Escrita', 2 => 'Leitura'] as $domain => $label)
                <h3>{{ $label }}</h3>
                <dl>@foreach($currentLevels->get($domain, collect()) as $level)<dt><strong>{{ $level->label }}</strong></dt><dd>{{ $level->description }}</dd>@endforeach</dl>
            @endforeach
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Observações registradas no bimestre</h2><p>Última revisão de cada observação desta turma, na rubrica original. Revisões anteriores permanecem preservadas.</p></div></div>
        <div class="folha-corpo">
            @forelse($entries as $entry)
                <div class="alfabetizacao-aluno">
                    <h3>{{ $entry->full_name }}</h3>
                    @forelse($observations->get($entry->id, collect()) as $observation)
                        @php
                            $original = $levels->get($observation->rubric_version_id);
                        @endphp
                        <div class="alfabetizacao-observacao">
                            <p><strong>{{ \Illuminate\Support\Carbon::parse($observation->observed_on)->format('d/m/Y') }}</strong> | Rubrica versão {{ $observation->version }} | Revisão {{ $observation->revision }}</p>
                            <p>Escrita: {{ $original->get(1)->get($observation->writing_level_code)->label }}. Leitura: {{ $original->get(2)->get($observation->reading_level_code)->label }}.</p>
                            @if($canRevise)
                                <details>
                                    <summary>Revisar observação</summary>
                                    <form class="alfabetizacao-form" method="POST" action="{{ route('school.literacy.versioned.revise', [...$params, 'versao' => $observation->id]) }}" autocomplete="off">
                                        @csrf
                                        <input type="hidden" name="bimestre" value="{{ $term }}">
                                        <label>Data da observação <input class="entrada" type="date" name="observado_em" min="{{ $min }}" max="{{ $max }}" value="{{ $observation->observed_on }}" required></label>
                                        @foreach([1 => 'Escrita', 2 => 'Leitura'] as $domain => $label)
                                            <label>{{ $label }} <select class="entrada" name="{{ mb_strtolower($label) }}" required>
                                                @foreach($original->get($domain, collect()) as $level)
                                                    <option value="{{ $level->level_code }}" @selected((int)$level->level_code === (int)($domain === 1 ? $observation->writing_level_code : $observation->reading_level_code))>{{ $level->label }} - {{ $level->description }}</option>
                                                @endforeach
                                            </select></label>
                                        @endforeach
                                        <label>Motivo da revisão <select class="entrada" name="motivo" required><option value="">Selecione</option>@foreach($reasons as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                                        <button class="botao" type="submit">Registrar revisão</button>
                                    </form>
                                </details>
                            @endif
                        </div>
                    @empty
                        <p>Sem observação versionada neste bimestre.</p>
                    @endforelse
                </div>
            @empty
                <p>Nenhuma matrícula elegível.</p>
            @endforelse
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Sondagem legada</h2><p>A data de lançamento não é a data observada. Registros anteriores, somente leitura e sem recodificação.</p></div></div>
        <div class="folha-corpo">
            @forelse($entries->filter(fn ($entry) => $legacy->has($entry->id)) as $entry)
                @php
                    $record = $legacy->get($entry->id);
                @endphp
                <p><strong>{{ $entry->full_name }}</strong>: {{ $legacyWriting[$record->writing] ?? 'Indisponível' }} / {{ $legacyReading[$record->reading] ?? 'Indisponível' }}</p>
            @empty
                <p>Nenhum registro legado neste bimestre.</p>
            @endforelse
        </div>
    </section>
@endsection
