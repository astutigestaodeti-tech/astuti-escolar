@extends('layouts.municipal')

@section('title', 'Conclusão da EJA')

@section('content')
    <section class="folha">
        <div class="folha-cabecalho">
            <h1>Conclusão da EJA</h1>
        </div>

        <div class="folha-corpo">
            <p>Confira as matrículas do segundo segmento da Educação de Jovens e Adultos em turmas encerradas.</p>
            <p>O encerramento da turma não significa, por si só, a conclusão de todo o segmento.</p>

            @if ($policy === null)
                <div class="nota">
                    <x-icon name="info" />
                    <div>
                        <strong>Configuração municipal pendente</strong>
                        <p>O município ainda não possui política de conclusão da EJA cadastrada. Solicite a configuração à administração responsável. Nenhuma decisão pode ser registrada neste momento.</p>
                    </div>
                </div>
            @else
                <dl class="ficha-dados">
                    <div>
                        <dt>Política municipal</dt>
                        <dd>Versão {{ $policy->version }}</dd>
                    </div>
                    <div>
                        <dt>Carga horária mínima</dt>
                        <dd>{{ \App\Documents\EjaCompletionPreview::formatMinutes($policy->required_minutes) }}</dd>
                    </div>
                </dl>
            @endif
        </div>

        <div class="tabela-rolagem" style="max-width:100%;overflow-x:auto">
            <table>
                <thead>
                    <tr>
                        <th>Estudante</th>
                        <th>Ano letivo</th>
                        <th>Turma</th>
                        <th>Resultado final</th>
                        <th>Última decisão nesta escola</th>
                        <th>Ação</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        @php
                            $result = $results->get($entry->id);
                            $version = $versions->get($entry->student_id);
                        @endphp
                        <tr>
                            <td>{{ $entry->student->full_name }}</td>
                            <td>{{ $entry->schoolYear->year }}</td>
                            <td>{{ $entry->schoolClass->name }}</td>
                            <td>
                                @if ($result === null || $result->confirmed_at === null)
                                    Pendente de confirmação
                                @elseif ($result->school_class_id !== $entry->school_class_id || $result->assessment_needs_review)
                                    A revisar
                                @elseif ($result->result === 'aprovado')
                                    Aprovado - conferir integralização
                                @elseif ($result->result === 'retido')
                                    Retido
                                @else
                                    Conclusão não comprovada
                                @endif
                            </td>
                            <td>
                                @if ($version === null)
                                    Sem decisão registrada
                                @else
                                    {{ $decisions[$version->decision] }}
                                    <small>(versão {{ $version->version }})</small>
                                    @if ($policy !== null && $version->policy_id !== $policy->id)
                                        <small>Política anterior. Conferir novamente.</small>
                                    @endif
                                @endif
                            </td>
                            <td>
                                <a href="{{ route('school.eja-completion.show', [
                                    $municipality->slug,
                                    $school->id,
                                    $entry->id,
                                ]) }}">Conferir</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6">Nenhuma matrícula da EJA anos finais em turma encerrada.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="folha-corpo">
            {{ $entries->links() }}
        </div>
    </section>
@endsection
