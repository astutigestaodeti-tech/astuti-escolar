@if ($lessonPermissions['view'])
    <section class="folha aula-painel" aria-labelledby="aula-titulo" id="conteudo-aula">
        <div class="folha-cabecalho">
            <div><h2 id="aula-titulo">Conteúdo da aula</h2><p>{{ $date->format('d/m/Y') }}. Não registre nomes nem situações de alunos aqui.</p></div>
            <a class="botao secundario" href="{{ route('school.classes.lessons.report', $params) }}">Conteúdos ministrados</a>
        </div>
        <div class="folha-corpo aula-campos">
            @if (session('lesson_status'))<p class="status-sucesso" role="status">{{ session('lesson_status') }}</p>@endif
            @if ($errors->getBag('lesson')->any())
                <div class="nota" role="alert"><strong>Confira o conteúdo da aula.</strong><ul>@foreach ($errors->getBag('lesson')->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif
            <form method="GET" action="{{ route('school.classes.attendance.index', $params) }}" class="aula-filtros">
                <label>Data da aula <input class="entrada" type="date" name="data" value="{{ $date->toDateString() }}" max="{{ today()->toDateString() }}" required></label>
                <label>Componente
                    <select class="entrada" name="componente_aula">
                        @if ($lessonPolivalent)<option value="polivalente" @selected($lessonComponent === null)>Polivalente (sem componente)</option>@endif
                        @foreach ($lessonComponents as $component)
                            <option value="{{ $component->id }}" @selected($lessonComponent === $component->id)>{{ $component->name }} @if (! $component->active)(inativo)@endif</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="botao secundario">Consultar</button>
            </form>
            @if ($lessonRecords->isNotEmpty())
                <ul class="aula-registros" aria-label="Conteúdos registrados nesta data">
                    @foreach ($lessonRecords as $lesson)
                        <li><a href="{{ route('school.classes.attendance.index', [...$params, 'data' => $date->toDateString(), 'componente_aula' => $lesson->curricular_component_id ?? 'polivalente']) }}#conteudo-aula">{{ $lesson->component?->name ?? 'Polivalente' }}</a> (versão {{ $lesson->version }})</li>
                    @endforeach
                </ul>
            @endif
            @if ($lessonRequiresConfirmation)
                <p class="texto-ajuda" role="status">
                    @if ($lessonConfirmation === null)
                        Aulas não confirmadas.
                    @else
                        {{ $lessonConfirmation->review_state === 'pending' ? 'A conferir pela direção' : 'Aulas confirmadas' }}:
                        {{ $lessonConfirmation->given_count }} dadas, {{ $lessonConfirmation->not_given_count }} não dadas.
                        @if ($lessonConfirmation->replacement_date) Reposição de {{ $lessonConfirmation->replacement_date->format('d/m/Y') }} ({{ $lessonConfirmation->replacement_count }} aulas). @endif
                    @endif
                </p>
            @endif
            @if (! $lessonCanEdit)
                <p class="texto-ajuda">Consulta somente. @if ($lessonClosed) Ano letivo encerrado. @elseif (! $lessonDateAllowed) Data fora do ano letivo. @elseif ($periodClosed && ! $lessonPermissions['director']) Período fechado. Somente direção e coordenação podem corrigir. @elseif (! $lessonPermissions['write']) Seu perfil não pode editar o conteúdo. @else Selecione um componente válido. @endif</p>
                @if ($lessonSelected)
                    <dl class="aula-leitura">
                        <div><dt>Conteúdo</dt><dd>{{ $lessonSelected->content }}</dd></div>
                        <div><dt>Atividade ou tarefa</dt><dd>{{ $lessonSelected->activity ?? 'Não registrada' }}</dd></div>
                        <div><dt>BNCC</dt><dd>{{ implode(', ', $lessonSelected->bncc_codes) ?: 'Não registrada' }}</dd></div>
                    </dl>
                @else
                    <p>Nenhum conteúdo registrado para esta seleção.</p>
                @endif
            @else
                @if ($periodClosed)<p class="texto-ajuda" role="status">Período fechado. A correção exige motivo e segundo fator recente.</p>@endif
                <form method="POST" action="{{ route('school.classes.lessons.store', $params) }}" class="aula-campos">
                    @csrf
                    <input type="hidden" name="school_year_id" value="{{ $class->school_year_id }}">
                    <input type="hidden" name="data" value="{{ $date->toDateString() }}">
                    <input type="hidden" name="componente" value="{{ $lessonComponent }}">
                    <input type="hidden" name="versao" value="{{ $lessonSelected?->version ?? 0 }}">
                    @if ($lessonRequiresConfirmation)
                        <input type="hidden" name="confirmation_version" value="{{ $lessonConfirmation?->version ?? 0 }}">
                        <input type="hidden" name="confirmation_operation_id" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <p class="texto-ajuda">Previsão para esta data: {{ $lessonPlanned ?? 'Desconhecida' }}. Confirme as quantidades efetivas; a previsão não é uma confirmação.</p>
                        <div class="aula-filtros">
                            <label>Aulas dadas *
                                <input class="entrada" name="aulas_dadas" type="number" min="0" max="24" required value="{{ $lessonConfirmation?->given_count ?? $lessonPlanned }}">
                            </label>
                            <label>Aulas não dadas *
                                <input class="entrada" name="aulas_nao_dadas" type="number" min="0" max="24" required value="{{ $lessonConfirmation?->not_given_count ?? 0 }}">
                            </label>
                            <label>Motivo das aulas não dadas
                                <select class="entrada" name="motivo_nao_dadas">
                                    <option value="">Não se aplica</option>
                                    @foreach (\App\Models\Tenant\LessonConfirmation::REASONS as $code => $label)
                                        <option value="{{ $code }}" @selected($lessonConfirmation?->not_given_reason === $code)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                        </div>
                        <label>Data original da reposição (se houver)
                            <input class="entrada" type="date" name="reposicao_data" min="{{ $class->schoolYear->start_date->toDateString() }}" max="{{ $date->copy()->subDay()->toDateString() }}" value="{{ $lessonConfirmation?->replacement_date?->toDateString() }}">
                        </label>
                        @if ($lessonPermissions['director'])
                            <label>Docente que ministrou as aulas
                                <select class="entrada" name="docente_atribuicao">
                                    <option value="">Selecione se houver aulas dadas</option>
                                    @foreach ($lessonAssignments as $assignment)
                                        <option value="{{ $assignment->id }}" @selected($lessonConfirmation?->teacher_assignment_id === $assignment->id)>{{ $assignment->staffMember?->full_name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($lessonConfirmation?->review_state === 'pending')
                                <label><span><input type="checkbox" name="conferir_aulas" value="1"> Conferir e confirmar a reposição ou aula extra registrada</span></label>
                            @endif
                        @endif
                        <p class="texto-ajuda">Reposições e aulas extras aguardam conferência. Se nenhuma aula foi dada, não invente conteúdo.</p>
                    @endif
                    <label>Conteúdo trabalhado {{ $lessonRequiresConfirmation ? '(obrigatório se houve aulas dadas)' : '*' }}
                        <textarea class="entrada" name="conteudo" rows="4" maxlength="1000" @if (! $lessonRequiresConfirmation) required @endif>{{ $lessonSelected?->content }}</textarea>
                    </label>
                    <label>Atividade ou tarefa (opcional)
                        <textarea class="entrada" name="atividade" rows="3" maxlength="500">{{ $lessonSelected?->activity }}</textarea>
                    </label>
                    <label>Códigos BNCC (opcional)
                        <input class="entrada" type="text" name="bncc" maxlength="300" value="{{ implode(', ', $lessonSelected?->bncc_codes ?? []) }}" placeholder="EF01LP01, EI03ET01">
                    </label>
                    <p class="texto-ajuda">Até 10 códigos, separados por vírgula, espaço ou ponto e vírgula. Apenas o formato é conferido.</p>
                    @if ($lessonPermissions['director'] || $historical)
                        <label>Motivo do registro ou correção *
                            <textarea class="entrada" name="motivo" rows="2" minlength="10" maxlength="500" required></textarea>
                        </label>
                        <p class="texto-ajuda">Informe de 10 a 500 caracteres, sem dados de alunos. Exige segundo fator recente. <a href="{{ route('two-factor.challenge') }}">Confirmar novamente</a>, se necessário.</p>
                    @endif
                    <button type="submit" class="botao primario">{{ $lessonRequiresConfirmation ? 'Salvar conteúdo e confirmar aulas' : 'Salvar conteúdo' }}</button>
                </form>
            @endif
        </div>
    </section>
@endif
