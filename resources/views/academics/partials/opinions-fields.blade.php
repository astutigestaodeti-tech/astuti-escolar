<input type="hidden" name="matricula" value="{{ $entry->id }}">
<input type="hidden" name="periodo" value="{{ $period->id }}">
<input type="hidden" name="action" value="{{ $operation }}">
<input type="hidden" name="policy_version" value="{{ $row['policy']['version'] }}">
<input type="hidden" name="revision" value="{{ $latest?->revision ?? 0 }}">
<input type="hidden" name="sem_parecer" value="{{ $missingOnly ? 1 : 0 }}">
