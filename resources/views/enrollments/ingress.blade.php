@extends('layouts.municipal')

@section('title', 'Matricular aluno já cadastrado')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/ingresso-matriculas.css') }}?v={{ filemtime(public_path('css/ingresso-matriculas.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Matrículas de {{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Ingresso</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Secretaria escolar</span><h1>Matricular aluno já cadastrado</h1><p>{{ $school->name }}. Localize a pessoa, confira sua identidade e crie uma matrícula, sem duplicar o cadastro.</p></div>
    </div>
    <div class="nota"><x-icon name="info" /><div><strong>Retorno real à rede</strong><p>Use este ingresso para aluno que saiu, abandonou ou foi transferido e retorna. Informe início posterior ao encerramento anterior. A nova matrícula não altera matrículas anteriores, chamadas, notas nem documentos já registrados.</p><p>Se houver óbito lançado por erro ou arquivamento indevido, use a correção administrativa, não o retorno comum.</p>@can('deleteEnrollment', [$school, $municipality])<p><a href="{{ route('school.enrollments.corrections.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Correções administrativas desta escola</a></p>@endcan</div></div>
    @if ($errors->any())
        <div class="nota" role="alert"><x-icon name="info" /><div>@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
    @endif
    <section class="folha" aria-labelledby="ingresso-busca-titulo">
        <div class="folha-cabecalho"><div><h2 id="ingresso-busca-titulo">Localizar pessoa</h2><p>Nome completo e nascimento, ou documento completo. Os dados da busca não são exibidos novamente.</p></div></div>
        <div class="folha-corpo">
            <form method="POST" action="{{ route('school.enrollments.ingress.search', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}" role="search" autocomplete="off">
                @csrf
                <div class="ingresso-matriculas-campos">
                    <div><label for="ingresso-name">Nome completo</label><input class="entrada" id="ingresso-name" name="name" maxlength="120"></div>
                    <div><label for="ingresso-birth">Nascimento</label><input class="entrada" id="ingresso-birth" type="date" name="birth_date"></div>
                    <div><label for="ingresso-ra">RA completo</label><input class="entrada" id="ingresso-ra" name="ra" maxlength="32"></div>
                    <div><label for="ingresso-cpf">CPF completo</label><input class="entrada" id="ingresso-cpf" name="cpf" maxlength="20" inputmode="numeric"></div>
                </div>
                <div class="formulario-acoes"><button class="botao" type="submit"><x-icon name="busca" :size="16" /> Pesquisar</button></div>
            </form>
        </div>
    </section>
    @if ($message)
        <div class="nota" role="status"><x-icon name="info" /><p>{{ $message }}</p></div>
    @elseif ($searched && $results === [])
        <div class="nota" role="status"><x-icon name="info" /><p>Nenhum aluno localizado com esses dados. Confira antes de cadastrar uma nova pessoa.</p></div>
    @endif
    @foreach ($results as $result)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>{{ $result['name'] }}</h2><p>Nascimento: {{ $result['birth'] ?? 'Não informado' }}</p></div></div>
            <div class="folha-corpo">
                <p>Vínculos ativos: {{ $result['schools'] === [] ? 'Nenhum localizado' : implode('; ', $result['schools']) }}</p>
                <form method="POST" action="{{ route('school.enrollments.ingress.store', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">
                    @csrf
                    <input type="hidden" name="confirmation" value="{{ $result['confirmation'] }}">
                    <div class="ingresso-matriculas-campos">
                        <div><label for="ingresso-ano-{{ $loop->index }}">Ano letivo</label><select required class="entrada" id="ingresso-ano-{{ $loop->index }}" name="school_year_id"><option value="">Escolha</option>@foreach ($years as $year)<option value="{{ $year->id }}">{{ $year->year }}</option>@endforeach</select></div>
                        <div><label for="ingresso-inicio-{{ $loop->index }}">Data de início</label><input required class="entrada" type="date" name="started_at" id="ingresso-inicio-{{ $loop->index }}"></div>
                    </div>
                    <label class="ingresso-matriculas-confirmacao"><input type="checkbox" name="confirmar" value="1" required> Conferi a identidade. Criar nova matrícula sem turma, sem alterar as matrículas anteriores.</label>
                    <div class="formulario-acoes"><button class="botao" type="submit" @disabled($years->isEmpty())>Confirmar matrícula</button></div>
                </form>
            </div>
        </section>
    @endforeach
@endsection
