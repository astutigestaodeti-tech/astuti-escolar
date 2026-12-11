@extends('layouts.municipal')

@php
    $parameters = [
        'municipio' => $municipality->slug,
        'escola' => $school->id,
        'aluno' => $student->id,
    ];

    $url = route(
        'school.students.social-benefits.edit',
        $parameters,
    );
@endphp

@section('title', 'Cadastro social')
@section('body-class', 'pagina-cadastro-social')

@push('head')
    <link rel="stylesheet"
          href="{{ asset('css/student-social-benefits.css') }}?v={{ filemtime(public_path('css/student-social-benefits.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('school.students.show', $parameters) }}">
        {{ $student->full_name }}
    </a>

    <x-icon name="seta" :size="16" />

    <span aria-current="page">Cadastro social</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Acesso restrito</span>

            <h1>Cadastro social</h1>

            <p>{{ $student->full_name }} · {{ $school->name }}</p>
        </div>

        <a class="botao secundario"
           href="{{ route('school.students.show', $parameters) }}">
            Voltar à ficha do aluno
        </a>
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status">
            {{ session('status') }}
        </div>
    @endif

    @error('social_benefit')
        <div class="erro" role="alert">
            {{ $message }}
        </div>
    @enderror

    <div class="nota" role="note">
        <x-icon name="escudo" />

        <div>
            <strong>Informações de acesso restrito</strong>

            <p>
                O NIS e a condição de beneficiário são opcionais.
                A falta dessas informações não impede a matrícula
                nem a frequência escolar.
            </p>

            <p>
                O cadastro representa a última informação registrada.
                Não constitui confirmação do Governo Federal.
            </p>

            <p>
                A consulta, a visualização do NIS completo
                e as alterações são auditadas.
            </p>
        </div>
    </div>

    <section class="folha"
             aria-labelledby="titulo-informacoes-sociais">
        <div class="folha-cabecalho">
            <div>
                <h2 id="titulo-informacoes-sociais">
                    Informações registradas
                </h2>
            </div>
        </div>

        <div class="folha-corpo">
            <dl class="cadastro-social-dados">
                <div>
                    <dt>NIS</dt>

                    <dd>{{ $maskedNis ?? 'Não informado' }}</dd>
                </div>

                <div>
                    <dt>Beneficiário do Bolsa Família</dt>

                    <dd>{{ $beneficiary }}</dd>
                </div>

                <div>
                    <dt>Última atualização</dt>

                    <dd>{{ $updatedAt ?? 'Nenhuma atualização' }}</dd>
                </div>

                <div>
                    <dt>Atualizado por</dt>

                    <dd>{{ $updatedBy ?? 'Não informado' }}</dd>
                </div>
            </dl>

            @if ($maskedNis !== null)
                <div class="cadastro-social-reservado">
                    @if ($fullNis !== null)
                        <div class="nota cadastro-social-revelado">
                            <div>
                                <strong>NIS completo</strong>

                                <p>{{ $fullNis }}</p>

                                <a class="botao secundario"
                                   href="{{ $url }}">
                                    Ocultar NIS completo
                                </a>
                            </div>
                        </div>
                    @else
                        <a class="botao secundario"
                           href="{{ route(
                               'school.students.social-benefits.edit',
                               [...$parameters, 'revelar' => '1'],
                           ) }}">
                            Visualizar NIS completo
                        </a>
                    @endif
                </div>
            @endif
        </div>
    </section>

    <section class="folha cadastro-social-reservado"
             aria-labelledby="titulo-atualizacao-social">
        <div class="folha-cabecalho">
            <div>
                <h2 id="titulo-atualizacao-social">
                    Atualizar cadastro social
                </h2>

                <p>Todos os dados sociais são opcionais.</p>
            </div>
        </div>

        <div class="folha-corpo">
            <form method="POST"
                  autocomplete="off"
                  action="{{ route(
                      'school.students.social-benefits.update',
                      $parameters,
                  ) }}">
                @csrf

                <input type="hidden"
                       name="revision"
                       value="{{ $revision }}">

                <div class="formulario-grade">
                    <div class="formulario-campo">
                        <label class="rotulo" for="nis">
                            Novo NIS
                        </label>

                        <input class="entrada"
                               id="nis"
                               name="nis"
                               type="text"
                               inputmode="numeric"
                               pattern="[0-9]{11}"
                               maxlength="11"
                               autocomplete="off"
                               aria-describedby="ajuda-nis">

                        <small id="ajuda-nis">
                            Informe os 11 dígitos sem pontuação.
                            Deixe em branco para manter o NIS atual.
                        </small>
                    </div>

                    <div class="formulario-campo">
                        <label class="rotulo" for="beneficiary">
                            Beneficiário do Bolsa Família
                        </label>

                        <select class="entrada"
                                name="beneficiary"
                                id="beneficiary">
                            <option value="unknown"
                                @selected($beneficiary === 'Não informado')>
                                Não informado
                            </option>

                            <option value="yes"
                                @selected($beneficiary === 'Sim')>
                                Sim
                            </option>

                            <option value="no"
                                @selected($beneficiary === 'Não')>
                                Não
                            </option>
                        </select>
                    </div>
                </div>

                @if ($maskedNis !== null)
                    <div class="cadastro-social-remover">
                        <label>
                            <input type="checkbox"
                                   name="remove_nis"
                                   value="1">

                            Remover o NIS cadastrado
                        </label>
                    </div>
                @endif

                <div class="cadastro-social-acoes">
                    <button class="botao" type="submit">
                        Salvar cadastro social
                    </button>

                    <a class="botao secundario"
                       href="{{ route(
                           'school.students.show',
                           $parameters,
                       ) }}">
                        Cancelar
                    </a>
                </div>
            </form>
        </div>
    </section>
@endsection
