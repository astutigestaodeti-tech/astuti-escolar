@php
    $retomada = \App\Security\RetomadaFormulario::current(request());
@endphp
@if ($retomada)
    <section class="folha" data-retomada aria-labelledby="titulo-retomada">
        <div class="folha-cabecalho"><h2 id="titulo-retomada">Confirme o código do aplicativo para salvar</h2></div>
        <div class="folha-corpo">
            <p>{{ $retomada['retry'] ? 'Os dados digitados foram preservados. Confira os dados na tela; confirmar reenvia a solicitação original.' : 'Confirme o código e depois salve novamente. Campos protegidos e arquivos precisam ser informados de novo.' }}</p>
            <form method="POST" action="{{ route('two-factor.verify') }}" data-retomada-code class="politica-avaliacao-form">
                @csrf
                <label for="retomada-code" class="rotulo">Código de 6 dígitos</label>
                <input id="retomada-code" class="entrada" name="code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required>
                <button class="botao" type="submit">{{ $retomada['retry'] ? 'Confirmar e salvar' : 'Confirmar código' }}</button>
                <p data-retomada-message role="status"></p>
            </form>
            @if ($retomada['retry'])
                <form method="POST" action="{{ $retomada['action'] }}" data-retomada-replay hidden>
                    @csrf
                    @foreach (\App\Security\RetomadaFormulario::fields(session()->getOldInput()) as $field)
                        <input type="hidden" name="{{ $field['name'] }}" value="{{ $field['value'] }}">
                    @endforeach
                </form>
            @endif
        </div>
    </section>
    <script defer src="{{ asset('js/retomada-formulario.js') }}?v={{ filemtime(public_path('js/retomada-formulario.js')) }}"></script>
@endif
