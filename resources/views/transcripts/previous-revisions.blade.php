<div class="historico-registro">
    <p><strong>{{ $record->confirmed_at !== null ? 'Conferido pela direção' : 'Sem documento de origem conferido' }}</strong></p>
    @if ($record->confirmed_at !== null && $record->source_type === null)
        <p>Confirmação expressa sem documento de origem identificado.</p>
    @endif
    <p>Tipo: {{ ['historico' => 'Histórico de outra rede', 'declaracao' => 'Declaração', 'ata' => 'Ata', 'outro' => 'Outro'][$record->source_type] ?? 'Não informado' }}. Documento: {{ $record->source_reference ?? 'Não informado' }}. Escala original: {{ $record->original_scale ?? 'Não informada' }}. Carga horária: {{ $record->workload_hours === null ? 'Não informada' : str_replace('.', ',', $record->workload_hours).' h' }}.</p>
    <h4>Histórico de revisões</h4>
    @foreach ($record->revisions as $revision)
        <div class="historico-registro">
            <strong>Revisão {{ $revision->revision_number }}</strong>
            <p>{{ $revision->author_name ?? 'Autoria legada sem nome identificado' }} - {{ $revision->recorded_at->format('d/m/Y H:i') }}</p>
            <p>Motivo: {{ $revision->reason ?? 'Registro inicial' }}</p>
            <p>{{ isset($revision->content['deleted_at']) ? 'Arquivado' : (isset($revision->content['confirmed_at']) ? 'Conferido pela direção' : 'Sem documento de origem conferido') }}</p>
        </div>
    @endforeach
</div>
