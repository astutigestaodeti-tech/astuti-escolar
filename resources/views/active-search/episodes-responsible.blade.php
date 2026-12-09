<label>Responsável escolar <select class="entrada" name="responsavel" required>
    <option value="">Selecione</option>
    @foreach ($responsibles as $id => $name)
        @if ($id !== ($exclude ?? null))
            <option value="{{ $id }}">{{ $name }}</option>
        @endif
    @endforeach
</select></label>
@if ($responsibles === [])<p class="apoio-pendencia">Nenhum responsável escolar disponível. Confira os papéis e escopos existentes.</p>@endif
