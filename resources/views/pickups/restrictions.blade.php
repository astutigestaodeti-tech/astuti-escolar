@extends('layouts.municipal')

@php
    $parametros = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp

@section('title', 'Restrições de retirada - '.$student->full_name)

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('school.students.show', $parametros) }}">{{ $student->full_name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Restrições de retirada</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Segurança na saída</span><h1>Restrições de retirada</h1><p>{{ $student->full_name }}. A gestão confere a documentação vigente fora deste sistema. Não transcreva decisões judiciais.</p></div>
        <a class="botao secundario" href="{{ route('school.students.show', $parametros) }}#quem-pode-buscar">Voltar à ficha</a>
    </div>
    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="status-erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif
    <section class="folha formulario-aluno" aria-labelledby="nova-restricao">
        <div class="folha-cabecalho"><div><h2 id="nova-restricao">Registrar impedimento</h2><p>A restrição não exclui o vínculo familiar. As demais pessoas precisam de conferência expressa.</p></div></div>
        <form method="POST" action="{{ route('school.students.pickup-restrictions.store', $parametros) }}">
            @csrf
            <div class="formulario-grade">
                <div class="formulario-campo largo">
                    <label class="rotulo" for="target">Pessoa impedida</label>
                    <select class="entrada" id="target" name="target" required>
                        <option value="">Selecione</option>
                        <option value="unknown">Identidade ainda não confirmada (suspende o fluxo ordinário)</option>
                        @foreach ($candidates as $candidate)
                            <option value="{{ $candidate['token'] }}">{{ $candidate['name'] }} ({{ $candidate['type'] === 'guardian' ? 'responsável' : 'pessoa cadastrada' }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="formulario-campo largo"><label><input type="checkbox" name="confirmed" value="1" required> Conferi a determinação vigente e assumo a responsabilidade pelo registro.</label></div>
            </div>
            <div class="formulario-acoes"><button class="botao" type="submit">Registrar restrição</button></div>
        </form>
    </section>
    @forelse ($restrictions as $restriction)
        @php
            $target = collect($candidates)->first(fn ($candidate) => $candidate['type'] === $restriction->blocked_type && $candidate['id'] === $restriction->blocked_id);
            $verified = json_decode($restriction->verified_candidates, true, flags: JSON_THROW_ON_ERROR);
            $active = $restriction->closed_at === null;
            $params = [...$parametros, 'restricao' => $restriction->id];
        @endphp
        <section class="folha formulario-aluno" aria-labelledby="restricao-{{ $restriction->id }}">
            <div class="folha-cabecalho"><div><h2 id="restricao-{{ $restriction->id }}">{{ $active ? 'Restrição vigente' : 'Restrição encerrada' }}</h2><p>{{ $restriction->blocked_type === null ? 'Identidade não confirmada' : ($target['name'] ?? 'Cadastro original não vinculado') }}</p></div></div>
            <div class="folha-corpo">
                <p>Registro: {{ \Illuminate\Support\Carbon::parse($restriction->recorded_at)->format('d/m/Y H:i') }}. {{ \App\Support\Plural::de(count($verified), 'conferência registrada', 'conferências registradas') }}. Se o cadastro mudar, confira de novo.</p>
                @if (!$active)
                    <p>Encerrada em {{ \Illuminate\Support\Carbon::parse($restriction->closed_at)->format('d/m/Y H:i') }}.</p>
                @elseif ($restriction->blocked_type === null)
                    <p>Não é possível liberar candidatos enquanto a identidade não estiver confirmada. Procure a direção e siga o protocolo de segurança da rede.</p>
                @endif
            </div>
            @if ($active && $restriction->blocked_type !== null)
                <form method="POST" action="{{ route('school.students.pickup-restrictions.verify', $params) }}">
                    @csrf
                    <div class="formulario-grade">
                        <div class="formulario-campo largo">
                            <label class="rotulo" for="candidate-{{ $restriction->id }}">Conferir outra pessoa para retirada</label>
                            <select class="entrada" id="candidate-{{ $restriction->id }}" name="target" required>
                                <option value="">Selecione</option>
                                @foreach ($candidates as $candidate)
                                    @if (!$candidate['expired'] && !($candidate['type'] === $restriction->blocked_type && $candidate['id'] === $restriction->blocked_id))
                                        <option value="{{ $candidate['token'] }}">{{ $candidate['name'] }} ({{ $candidate['type'] === 'guardian' ? 'responsável' : 'pessoa cadastrada' }}){{ in_array(\Illuminate\Support\Str::afterLast($candidate['token'], ':'), $verified, true) ? ' - conferida' : '' }}</option>
                                    @endif
                                @endforeach
                            </select>
                        </div>
                        <div class="formulario-campo largo"><label><input type="checkbox" name="confirmed" value="1" required> Conferi a identidade, que esta pessoa não é a impedida e que pode retirar o aluno conforme a determinação vigente.</label></div>
                    </div>
                    <div class="formulario-acoes"><button class="botao" type="submit">Registrar conferência</button></div>
                </form>
                <form method="POST" action="{{ route('school.students.pickup-restrictions.clear', $params) }}">
                    @csrf
                    <div class="formulario-grade"><div class="formulario-campo largo"><label><input type="checkbox" name="confirmed" value="1" required> Suspender todas as liberações conferidas para esta restrição.</label></div></div>
                    <div class="formulario-acoes"><button class="botao secundario" type="submit">Cancelar conferências</button></div>
                </form>
            @endif
            @if ($active)
                <form method="POST" action="{{ route('school.students.pickup-restrictions.close', $params) }}">
                    @csrf
                    <div class="formulario-grade"><div class="formulario-campo largo"><label><input type="checkbox" name="confirmed" value="1" required> Conferi que o impedimento deixou de vigorar ou foi substituído por registro vigente correto. Entendo que encerrar a última restrição restaura a regra ordinária de retirada.</label></div></div>
                    <div class="formulario-acoes"><button class="botao secundario" type="submit">Encerrar restrição</button></div>
                </form>
            @endif
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhuma restrição registrada para este aluno.</p></div></section>
    @endforelse
@endsection
