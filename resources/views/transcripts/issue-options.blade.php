{{-- E05: opções da emissão. $defaults vem da via anterior na retificação. --}}
@php
    $defaults = $defaults ?? \App\Documents\TranscriptIssueOptions::DEFAULTS;
    $marcadas = old('standard_notes', $defaults['standard_note_ids']);
@endphp
<fieldset class="historico-opcoes">
    <legend>Quem assina</legend>
    <div class="formulario-grade">
        @foreach (\App\Documents\TranscriptIssueOptions::ROLES as $role => $titulo)
            @php($pessoas = $signers[$role] ?? collect())
            <div class="formulario-campo">
                <label class="rotulo" for="assina-{{ $role }}-{{ $suffix }}">{{ $titulo }}</label>
                <select class="entrada" id="assina-{{ $role }}-{{ $suffix }}" name="signers[{{ $role }}]">
                    @php($escolha = old('signers.'.$role, $defaults['signers'][$role] ?? null) ?? ($pessoas->count() === 1 ? $pessoas->first()->id : 'none'))
                    @foreach ($pessoas as $pessoa)<option value="{{ $pessoa->id }}" @selected($escolha === $pessoa->id)>{{ $pessoa->full_name }}</option>@endforeach
                    <option value="none" @selected($escolha === 'none')>Só o cargo, sem nome</option>
                </select>
                @if ($pessoas->isEmpty())<p class="texto-ajuda">Nenhuma pessoa ativa neste cargo no quadro da escola.</p>@endif
            </div>
        @endforeach
    </div>
</fieldset>
@if ($standardNotes->isNotEmpty())
    <fieldset class="historico-opcoes">
        <legend>Observações padrão da Secretaria</legend>
        @foreach ($standardNotes as $nota)
            <label class="historico-opcao"><input type="checkbox" name="standard_notes[]" value="{{ $nota->id }}" @checked(in_array($nota->id, $marcadas, true))>
                <span><strong>{{ $nota->title }}</strong> {{ $nota->body }}</span></label>
        @endforeach
    </fieldset>
@endif
@if ($hasRetained)
    <label class="historico-opcao"><input type="checkbox" name="omit_retained" value="1" @checked(old('omit_retained', $defaults['omit_retained']))>
        <span>Não listar os anos com retenção. A via avisa que eles foram deixados de fora.</span></label>
@endif
