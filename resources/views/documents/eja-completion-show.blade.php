@extends('layouts.municipal')

@section('title', 'Conferência da conclusão da EJA')

@section('content')
    <section class="folha">
        <div class="folha-cabecalho">
            <h1>Conferência da conclusão da EJA</h1>
        </div>

        <div class="folha-corpo">
            <p>
                <a href="{{ route('school.eja-completion.index', [
                    $municipality->slug,
                    $school->id,
                ]) }}">Voltar à lista de matrículas</a>
            </p>

            <dl class="ficha-dados">
                <div>
                    <dt>Estudante</dt>
                    <dd>{{ $entry->student->full_name }}</dd>
                </div>
                <div>
                    <dt>Escola</dt>
                    <dd>{{ $school->name }}</dd>
                </div>
                <div>
                    <dt>Ano letivo</dt>
                    <dd>{{ $entry->schoolYear->year }}</dd>
                </div>
                <div>
                    <dt>Turma</dt>
                    <dd>{{ $entry->schoolClass->name }}</dd>
                </div>
                <div>
                    <dt>Etapa</dt>
                    <dd>EJA anos finais do Ensino Fundamental - segundo segmento</dd>
                </div>
            </dl>

            @if (session('status'))
                <div class="nota" role="status">
                    <x-icon name="info" />
                    <div><p>{{ session('status') }}</p></div>
                </div>
            @endif

            @if ($errors->any())
                <div class="nota" role="alert">
                    <x-icon name="info" />
                    <div>
                        <strong>A decisão não foi registrada.</strong>
                        <ul>
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                        <p>Confira novamente as informações antes de enviar.</p>
                    </div>
                </div>
            @endif

            <div class="nota">
                <x-icon name="escudo" />
                <div>
                    <strong>Decisão acadêmica, não emissão de certificado</strong>
                    <p>O reconhecimento exige conferência do percurso completo, da aprovação, da carga horária e das fontes documentais. Esta tela não emite certificados.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="folha">
        <div class="folha-cabecalho">
            <h2>Política municipal e apuração acadêmica</h2>
        </div>

        <div class="folha-corpo">
            @if ($policy === null)
                <div class="nota">
                    <x-icon name="info" />
                    <div>
                        <strong>Configuração municipal pendente</strong>
                        <p>O município ainda não possui política de conclusão da EJA cadastrada. Nenhuma decisão poderá ser confirmada até a configuração pela autoridade responsável.</p>
                    </div>
                </div>
            @else
                <dl class="ficha-dados">
                    <div>
                        <dt>Versão da política</dt>
                        <dd>{{ $policy->version }}</dd>
                    </div>
                    <div>
                        <dt>Carga horária mínima exigida</dt>
                        <dd>{{ \App\Documents\EjaCompletionPreview::formatMinutes($policy->required_minutes) }}</dd>
                    </div>
                    <div>
                        <dt>Autoridade responsável</dt>
                        <dd>
                            {{ match ($policy->confirmation_role) {
                                'school_director' => 'Direção escolar',
                                'school_secretary' => 'Secretaria escolar',
                                'both' => 'Direção ou secretaria escolar',
                                default => 'Não definida',
                            } }}
                        </dd>
                    </div>
                    <div>
                        <dt>Amparo normativo</dt>
                        <dd>{{ $policy->normative_reference }}</dd>
                    </div>
                </dl>
            @endif

            <p>
                <strong>Resultado e fechamento:</strong>
                {{ $assessment['approved']
                    ? 'Resultado aprovado e fechamento conferidos.'
                    : 'Existem requisitos acadêmicos pendentes.' }}
            </p>

            @if ($assessment['pending'] !== [])
                <div class="nota">
                    <x-icon name="info" />
                    <div>
                        <strong>Pendências encontradas</strong>
                        <ul>
                            @foreach ($assessment['pending'] as $pending)
                                <li>{{ $pending }}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif

            @if ($latest !== null)
                <p>
                    <strong>Última carga reconhecida nesta escola:</strong>
                    {{ \App\Documents\EjaCompletionPreview::formatMinutes($latest->recognized_minutes) }}
                    (versão {{ $latest->version }}).
                </p>
            @else
                <p>Nenhuma decisão acadêmica registrada nesta escola.</p>
            @endif
        </div>
    </section>

    <section class="folha">
        <div class="folha-cabecalho">
            <h2>Unidades curriculares e fontes de comprovação</h2>
        </div>

        <div class="folha-corpo">
            <p>As fontes abaixo são candidatas ao reconhecimento. A indicação de uma fonte não comprova automaticamente que a unidade curricular foi integralizada.</p>
            <p>A soma definitiva será calculada pelo sistema na confirmação, considerando a capacidade de cada fonte e impedindo contagem em duplicidade.</p>

            @if (! $canConfirm)
                <p><strong>
                    {{ $policy === null
                        ? 'Confirmação indisponível até a configuração municipal.'
                        : 'Confirmação indisponível para o seu perfil ou para esta configuração curricular.' }}
                </strong></p>
            @endif
        </div>

        @if ($canConfirm)
            <form method="POST" action="{{ route('school.eja-completion.store', [
                $municipality->slug,
                $school->id,
                $entry->id,
            ]) }}">
                @csrf
                <input type="hidden" name="policy_id" value="{{ $policy->id }}">
                <input type="hidden" name="expected_version" value="{{ $latest?->version ?? 0 }}">
        @endif

        <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Módulo</th>
                        <th>Área e componente</th>
                        <th>Carga da unidade</th>
                        <th>Fonte curricular</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($assessment['units'] as $unit)
                        <tr>
                            <td>{{ $unit['module'] }}</td>
                            <td>
                                {{ $unit['component'] }}
                                <small>{{ $unit['area'] }}</small>
                            </td>
                            <td>{{ \App\Documents\EjaCompletionPreview::formatMinutes($unit['minutes']) }}</td>
                            <td>
                                @if ($unit['options'] === [])
                                    <strong>Pendente</strong>
                                    <ul>
                                        @foreach ($unit['pending'] as $pending)
                                            <li>{{ $pending }}</li>
                                        @endforeach
                                    </ul>
                                @elseif ($canConfirm)
                                    <label for="eja-unit-{{ $unit['id'] }}">
                                        Fonte para {{ $unit['component'] }}
                                    </label>
                                    <select
                                        id="eja-unit-{{ $unit['id'] }}"
                                        name="sources[{{ $unit['id'] }}]"
                                        style="max-width:100%"
                                    >
                                        <option value="">Não reconhecer esta unidade</option>
                                        @foreach ($unit['options'] as $option)
                                            <option value="{{ $option['value'] }}">
                                                {{ $option['label'] }}
                                                (até {{ \App\Documents\EjaCompletionPreview::formatMinutes($option['capacity_minutes']) }})
                                            </option>
                                        @endforeach
                                    </select>
                                @else
                                    <ul>
                                        @foreach ($unit['options'] as $option)
                                            <li>
                                                {{ $option['label'] }}
                                                (até {{ \App\Documents\EjaCompletionPreview::formatMinutes($option['capacity_minutes']) }})
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4">Não há unidades disponíveis para conferência.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($canConfirm)
            <div class="folha-corpo">
                <h3>Registrar decisão</h3>

                <div class="campo">
                    <label for="eja-decision">Decisão</label>
                    <select id="eja-decision" name="decision" required>
                        <option value="">Selecione</option>
                        @if ($canRecognize)
                            <option value="reconhecida">Conclusão reconhecida</option>
                        @endif
                        <option value="nao_reconhecida">Conclusão não reconhecida</option>
                    </select>
                </div>

                <div class="campo">
                    <label for="eja-reason">Motivo</label>
                    <select id="eja-reason" name="reason_code" required>
                        <option value="">Selecione o motivo correspondente</option>
                        @foreach ($reasons as $code => $reason)
                            @if ($code !== 'integralizacao_confirmada' || $canRecognize)
                                <option value="{{ $code }}">{{ $reason }}</option>
                            @endif
                        @endforeach
                    </select>
                </div>

                <div class="campo">
                    <label for="eja-completed-on">Data de conclusão</label>
                    <input
                        id="eja-completed-on"
                        type="date"
                        name="completed_on"
                        min="{{ $entry->schoolYear->start_date->toDateString() }}"
                        max="{{ min(today()->toDateString(), $entry->schoolYear->end_date->toDateString()) }}"
                    >
                    <small>Preencha somente para conclusão reconhecida.</small>
                </div>

                <p>
                    <label>
                        <input type="checkbox" name="ciencia" value="1" required>
                        Confirmo que conferi as fontes selecionadas, sua correspondência com as unidades e módulos da EJA e a ausência de duplicidade de aproveitamento.
                    </label>
                </p>

                <p>O registro exige segundo fator recente. Uma nova versão preservará integralmente as anteriores.</p>

                <button type="submit" class="botao">
                    Registrar decisão acadêmica
                </button>
            </div>
            </form>
        @endif
    </section>

    <section class="folha">
        <div class="folha-cabecalho">
            <h2>Histórico de decisões nesta escola</h2>
        </div>

        <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Versão</th>
                        <th>Decisão</th>
                        <th>Carga exigida</th>
                        <th>Carga reconhecida</th>
                        <th>Motivo</th>
                        <th>Conclusão</th>
                        <th>Confirmação</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($history as $version)
                        <tr>
                            <td>{{ $version->version }}</td>
                            <td>{{ $decisions[$version->decision] }}</td>
                            <td>{{ \App\Documents\EjaCompletionPreview::formatMinutes($version->required_minutes) }}</td>
                            <td>{{ \App\Documents\EjaCompletionPreview::formatMinutes($version->recognized_minutes) }}</td>
                            <td>{{ $reasons[$version->reason_code] }}</td>
                            <td>{{ $version->completed_on?->format('d/m/Y') ?? 'Não reconhecida' }}</td>
                            <td>{{ $version->confirmed_at->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">Nenhuma decisão anterior registrada nesta escola.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="folha-corpo">
            {{ $history->links() }}
            <p>As versões anteriores são preservadas para rastreabilidade. Nenhum registro histórico é alterado ou excluído por esta tela.</p>
        </div>
    </section>
@endsection
