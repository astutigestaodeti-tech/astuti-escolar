@if ($window['label'])
    <p class="texto-ajuda" role="note">
        @isset($stageLabel)<strong>{{ $stageLabel }}:</strong> @endisset
        {{ $window['label'] }}
        @if ($window['warning']) <strong>Prazo termina em até 3 dias.</strong> @endif
    </p>
@endif
