<p><strong>{{ $session['state'] }}</strong> | {{ $session['time'] }} | {{ $session['space'] }}</p>
<p>Professor AEE: {{ $session['teacher'] }}. Oferta versão {{ $session['offerRevision'] }}.</p>
<p>Presença no AEE: {{ $session['presence'] ?? 'Não registrada / não aplicável' }}. Cancelamento: {{ $session['reason'] ?? 'Não registrado / não aplicável' }}.</p>
